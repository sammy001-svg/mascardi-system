<?php
/**
 * Finance notifications: who hears about money, inside the system and out.
 *
 * Inside (the bell), to the people whose work it is:
 *   a credit payment recorded        the finance team + the account's manager
 *   an account paid in full          the managers + the account's manager
 *   a payment reversed or corrected, terms amended, an account sent to the
 *   lawyers or put in default        the managers
 *   an account handed to a manager   that manager
 *   a new finance plan               the finance team
 *   a payment taken at the till or a registration-charges payment
 *                                    the finance team and the cashiers
 *   every morning                    the finance team: what falls due today,
 *                                    what went overdue yesterday, and the
 *                                    accounts past their last reminder that need
 *                                    a call; each account manager: their own
 *                                    accounts that went overdue
 *
 * Outside, to the customer, alongside the e-mails the credit book already
 * sends (receipts and reminders): the same news in their client portal inbox,
 * and by SMS and WhatsApp when those are switched on. Everything they are sent
 * is recorded on their client account (Clients › account › Messages), the
 * e-mails included. A new finance plan, a registration-charges payment and a
 * payment at the till also reach them this way.
 *
 * Every switch is in Finance › Reminder settings › Notifications. Nothing here
 * ever stops the thing that triggered it: a payment is recorded whether or not
 * anybody could be told about it.
 */

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/notifications.php';

if (!function_exists('finNotifyConfig')) {

function finNotifyConfig(): array
{
    $on = static fn(string $k, string $d = '1') => getSetting($k, $d) === '1';
    return [
        'staff_payment'   => $on('fin_notify_payment'),
        'staff_cleared'   => $on('fin_notify_cleared'),
        'staff_changes'   => $on('fin_notify_changes'),
        'staff_new_plan'  => $on('fin_notify_new_plan'),
        'staff_digest'    => $on('fin_notify_digest'),
        'digest_hour'     => max(5, min(12, (int)getSetting('fin_notify_digest_hour', '8'))),
        'client_portal'   => $on('fin_client_portal'),
        'client_sms'      => $on('fin_client_sms', '0'),
        'client_whatsapp' => $on('fin_client_whatsapp'),
        'client_new_plan' => $on('fin_client_new_plan'),
        'client_till'     => $on('fin_client_till'),
    ];
}

/** The roles behind each audience. */
function finAudience(string $who): array
{
    return match ($who) {
        'team'     => ['finance_manager', 'accountant'],
        'cash'     => ['finance_manager', 'accountant', 'cashier'],
        'managers' => ['finance_manager', 'general_manager', 'admin', 'super_admin'],
        default    => [],
    };
}

/**
 * A bell notification to an audience and to particular people (an account's
 * manager), once each, and never to whoever did the thing.
 */
function finNotifyStaff(string $audience, string $type, string $title, string $message, string $link, array $alsoUsers = [], bool $skipActor = true): void
{
    try {
        $db  = getDB();
        $ids = [];
        $roles = finAudience($audience);
        if ($roles) {
            $st = $db->prepare("SELECT id FROM users WHERE status = 'active' AND role IN (" . implode(',', array_fill(0, count($roles), '?')) . ")");
            $st->execute($roles);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $u) $ids[(int)$u] = true;
        }
        foreach ($alsoUsers as $u) if ((int)$u > 0) $ids[(int)$u] = true;
        if ($skipActor) {
            $me = function_exists('authUser') && authUser() ? (int)authUser()['id'] : 0;
            unset($ids[$me]);
        }
        foreach (array_keys($ids) as $uid) {
            createNotification($uid, $type, mb_substr($title, 0, 150), mb_substr($message, 0, 480), $link);
        }
    } catch (\Throwable $e) {
        error_log('finNotifyStaff: ' . $e->getMessage());
    }
}

function finFirstName(string $name): string
{
    $f = trim(explode(' ', trim($name))[0] ?? '');
    return $f !== '' ? $f : 'there';
}

/** The buyer, the car and who looks after a credit account. */
function finAgreementInfo(PDO $db, int $agreementId): ?array
{
    try {
        $st = $db->prepare("SELECT a.id, a.reference, a.status, a.account_manager_id, a.lead_id, a.logbook_held,
                                   COALESCE(a.client_id, l.client_id) AS client_id,
                                   COALESCE(cl.name, l.name, a.ext_name) AS buyer,
                                   COALESCE(NULLIF(cl.phone, ''), l.phone, a.ext_phone) AS phone,
                                   COALESCE(NULLIF(cl.email, ''), l.email, a.ext_email) AS email,
                                   TRIM(CONCAT_WS(' ', c.year, COALESCE(c.make, a.ext_vehicle), c.model)) AS car,
                                   COALESCE(c.registration_number, a.ext_registration) AS reg
                              FROM credit_agreements a
                         LEFT JOIN crm_leads l  ON l.id  = a.lead_id
                         LEFT JOIN clients  cl ON cl.id = COALESCE(a.client_id, l.client_id)
                         LEFT JOIN cars     c  ON c.id  = COALESCE(a.car_id, l.pinned_car_id)
                             WHERE a.id = ?");
        $st->execute([$agreementId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        error_log('finAgreementInfo: ' . $e->getMessage());
        return null;
    }
    if (!$r) return null;
    $r['buyer'] = trim((string)$r['buyer']) ?: 'A buyer';
    $r['label'] = $r['buyer'] . ' (' . ($r['reference'] ?: '#' . $r['id']) . ')';
    $r['link']  = BASE_URL . '/modules/finance/account.php?id=' . (int)$r['id'];
    return $r;
}

/** The client record, when there is one. */
function finClientRow(PDO $db, int $clientId): ?array
{
    if ($clientId <= 0) return null;
    try {
        $st = $db->prepare("SELECT * FROM clients WHERE id = ?");
        $st->execute([$clientId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (\Throwable $e) { return null; }
}

/**
 * Tells a customer something on the portal, SMS and WhatsApp (as switched on),
 * and records the e-mail that was already sent about it, if one was.
 *
 * @param array      $to     ['client_id', 'phone', 'email'] at least
 * @param array|null $email  the e-mail already sent: ['status' => sent|failed|skipped, 'to', 'error']
 * @param bool       $withEmail  also send it by e-mail here (for news no other e-mail covers)
 */
function finNotifyClient(PDO $db, array $to, string $event, string $subject, string $text,
                         ?array $email = null, string $link = '', bool $withEmail = false, string $linkLabel = ''): void
{
    try {
        require_once __DIR__ . '/../../includes/client_notify.php';
        $cfg = finNotifyConfig();
        $later = [];
        if ($cfg['client_sms'])      $later[] = 'sms';
        if ($cfg['client_whatsapp']) $later[] = 'whatsapp';
        if ($withEmail)              $later[] = 'email';

        $client = finClientRow($db, (int)($to['client_id'] ?? 0));
        if ($client) {
            if ($email) {
                cnLog($db, (int)$client['id'], 'email', $event, $subject, $text, (string)($email['to'] ?? ''),
                      (string)$email['status'], (string)($email['error'] ?? ''), null);
            }
            if ($cfg['client_portal']) {
                cnSend($db, $client, $subject, $text, ['portal'], ['event' => $event, 'sent_by' => null, 'link_url' => $link]);
            }
            if ($later) {
                // After the page has gone: nobody recording a payment waits on a gateway.
                cnDefer(static function () use ($client, $subject, $text, $later, $event, $link, $linkLabel): void {
                    cnSend(getDB(), $client, $subject, $text, $later,
                           ['event' => $event, 'sent_by' => null, 'link_url' => $link, 'link_label' => $linkLabel]);
                });
            }
            return;
        }

        // An account brought in from the spreadsheet has no client record and
        // so no portal: straight to the phone.
        $phone = trim((string)($to['phone'] ?? ''));
        $later = array_values(array_diff($later, ['email']));
        if ($phone !== '' && $later) {
            cnDefer(static function () use ($phone, $subject, $text, $later, $event): void {
                if (in_array('sms', $later, true)) {
                    require_once __DIR__ . '/../../includes/sms.php';
                    if (smsEnabled()) sendSms($phone, mb_substr($subject . ': ' . $text, 0, 600), 'credit_' . $event, 0);
                }
                if (in_array('whatsapp', $later, true)) {
                    require_once __DIR__ . '/../../includes/whatsapp.php';
                    if (whatsappEnabled()) sendWhatsApp($phone, '*' . $subject . "*\n\n" . $text, $event, 0);
                }
            });
        }
    } catch (\Throwable $e) {
        error_log('finNotifyClient: ' . $e->getMessage());
    }
}

/** The sign-off on every message to a customer. */
function finSignOff(): string
{
    return "\n\nKind regards,\n" . getSetting('company_name', 'Mascardi') . ' Accounts';
}

// ── The events ───────────────────────────────────────────────────────────────

/** A payment recorded on a credit account (creditRecordPayment). */
function finAfterCreditPayment(PDO $db, int $agreementId, string $receipt, float $amount, string $paidOn,
                               array $sum, array $mail, bool $emailOn): void
{
    $info = finAgreementInfo($db, $agreementId);
    if (!$info) return;
    $cfg = finNotifyConfig();
    $settled = (float)$sum['balance'] <= 0.009;

    $text = 'Dear ' . finFirstName($info['buyer']) . ",\n\nThank you. We have received your payment of " . money($amount)
          . ' on ' . date('j M Y', strtotime($paidOn)) . ' (receipt ' . $receipt . ')'
          . ($info['car'] !== '' ? ' for your ' . $info['car'] : '') . ".\n\n"
          . ($settled
              ? 'Your account is now paid in full. Our team will be in touch about releasing the logbook and anything else held against the vehicle.'
              : 'Your balance is now ' . money((float)$sum['balance'])
                . (!empty($sum['next_due']) ? ', and your next instalment of ' . money((float)$sum['next_amount']) . ' is due on ' . date('j M Y', strtotime((string)$sum['next_due'])) : '') . '.')
          . finSignOff();
    $emailRec = null;
    if ($emailOn) {
        $note = strtolower((string)($mail['note'] ?? ''));
        $emailRec = ['status' => !empty($mail['sent']) ? 'sent' : (str_contains($note, 'no email') ? 'skipped' : 'failed'),
                     'to' => (string)($info['email'] ?? ''), 'error' => !empty($mail['sent']) ? '' : (string)($mail['note'] ?? '')];
    }
    finNotifyClient($db, $info, 'payment', $settled ? 'Paid in full — thank you' : 'Payment received — thank you', $text, $emailRec);

    if ($cfg['staff_payment']) {
        finNotifyStaff('team', 'payment', 'Credit payment: ' . money($amount),
            $info['label'] . ' paid ' . money($amount) . ' (' . $receipt . '). Balance ' . money((float)$sum['balance']) . '.',
            $info['link'], [(int)$info['account_manager_id']]);
    }
    if ($settled && $cfg['staff_cleared']) {
        finNotifyStaff('managers', 'payment', 'Paid in full: ' . $info['buyer'],
            $info['label'] . ' has cleared the account' . (!empty($info['logbook_held']) ? '. We hold the logbook: arrange its release.' : '.'),
            $info['link'], [(int)$info['account_manager_id']]);
    }
}

/** A reminder about an instalment (creditEmailReminder), on the customer's other channels. */
function finAfterCreditReminder(PDO $db, int $agreementId, array $inst, string $stage, array $sum, float $owedNow, array $mail): void
{
    $info = finAgreementInfo($db, $agreementId);
    if (!$info) return;
    $due   = date('j M Y', strtotime((string)$inst['due_date']));
    $first = finFirstName($info['buyer']);
    $car   = $info['car'] !== '' ? ' on your ' . $info['car'] : '';
    $pay   = '';
    if (function_exists('creditReminderConfig')) {
        $how = trim((string)creditReminderConfig()['how_to_pay']);
        if ($how !== '') $pay = "\n\nHow to pay: " . $how;
    }

    if (str_starts_with($stage, 'overdue')) {
        $days = (int)($inst['days_over'] ?? 0);
        $subject = 'Your instalment is overdue';
        $line = "Our records show that your instalment due on {$due}{$car} has not been received in full. It is now {$days} day"
              . ($days === 1 ? '' : 's') . ' overdue, with ' . money((float)$sum['overdue_amount']) . ' outstanding. '
              . 'Please pay as soon as you can, or reply to let us know when to expect it.';
    } elseif ($stage === 'due') {
        $subject = 'Your instalment is due today';
        $line = 'A reminder that your instalment of ' . money($owedNow) . "{$car} is due today.";
    } else {
        $subject = 'Your next instalment is due on ' . $due;
        $line = 'A friendly reminder that your next instalment of ' . money($owedNow) . "{$car} is due on {$due}.";
    }
    $text = "Dear {$first},\n\n{$line}\n\nYour total balance is " . money((float)$sum['balance']) . '.' . $pay
          . "\n\nIf you have already paid, thank you, and please ignore this message." . finSignOff();
    $note = strtolower((string)($mail['note'] ?? ''));
    $emailRec = ['status' => !empty($mail['sent']) ? 'sent' : (str_contains($note, 'no email') ? 'skipped' : 'failed'),
                 'to' => (string)($info['email'] ?? ''), 'error' => !empty($mail['sent']) ? '' : (string)($mail['note'] ?? '')];
    finNotifyClient($db, $info, 'instalment', $subject, $text, $emailRec);
}

/** A payment reversed (creditReversePayment). */
function finAfterCreditReversal(PDO $db, int $agreementId, string $receipt, float $amount, string $reason, float $balance): void
{
    if (!finNotifyConfig()['staff_changes']) return;
    $info = finAgreementInfo($db, $agreementId);
    if (!$info) return;
    $who = function_exists('authUser') && authUser() ? (string)authUser()['name'] : 'Somebody';
    finNotifyStaff('managers', 'warning', 'Payment reversed: ' . money($amount),
        $info['label'] . ': receipt ' . ($receipt ?: '—') . ' reversed by ' . $who . '. Reason: ' . $reason . '. Balance now ' . money($balance) . '.',
        $info['link'], [(int)$info['account_manager_id']]);
}

/** Terms amended or a payment corrected (creditEditTerms, creditEditPayment). */
function finAfterCreditChange(PDO $db, int $agreementId, string $what, array $changes): void
{
    if (!$changes || !finNotifyConfig()['staff_changes']) return;
    $info = finAgreementInfo($db, $agreementId);
    if (!$info) return;
    $who = function_exists('authUser') && authUser() ? (string)authUser()['name'] : 'Somebody';
    finNotifyStaff('managers', 'info', $what . ': ' . $info['buyer'],
        $info['label'] . ', by ' . $who . ': ' . implode('; ', $changes) . '.', $info['link']);
}

/** An account's status or manager changed (Finance › account › settings). */
function finAfterCreditSettings(PDO $db, int $agreementId, array $before, array $after): void
{
    $info = finAgreementInfo($db, $agreementId);
    if (!$info) return;
    $cfg = finNotifyConfig();
    $who = function_exists('authUser') && authUser() ? (string)authUser()['name'] : 'Somebody';

    $oldS = (string)($before['status'] ?? ''); $newS = (string)($after['status'] ?? '');
    if ($cfg['staff_changes'] && $oldS !== $newS) {
        $words = ['legal' => 'sent to the lawyers', 'defaulted' => 'marked in default', 'completed' => 'marked as completed',
                  'active' => 'set back to active', 'cancelled' => 'cancelled'];
        finNotifyStaff('managers', in_array($newS, ['legal', 'defaulted'], true) ? 'alert' : 'info',
            'Account ' . ($words[$newS] ?? 'changed') . ': ' . $info['buyer'],
            $info['label'] . ' was ' . ($words[$newS] ?? 'changed to ' . $newS) . ' by ' . $who . '.',
            $info['link'], [(int)$info['account_manager_id']]);
    }
    $oldM = (int)($before['account_manager_id'] ?? 0); $newM = (int)($after['account_manager_id'] ?? 0);
    if ($newM > 0 && $newM !== $oldM) {
        $me = function_exists('authUser') && authUser() ? (int)authUser()['id'] : 0;
        if ($newM !== $me) {
            createNotification($newM, 'info', 'You now look after ' . $info['buyer'],
                $info['label'] . ' was handed to you by ' . $who . '.', $info['link']);
        }
    }
}

/** A new finance plan saved on a lead (crm/view_lead.php). */
function finAfterNewPlan(PDO $db, int $agreementId, array $sched, float $principal, float $monthly, string $firstDue): void
{
    $info = finAgreementInfo($db, $agreementId);
    if (!$info) return;
    $cfg = finNotifyConfig();
    $count = (int)($sched['count'] ?? 0);
    $end   = !empty($sched['completion_date']) ? date('j M Y', strtotime((string)$sched['completion_date'])) : '';

    if ($cfg['staff_new_plan']) {
        finNotifyStaff('team', 'info', 'New finance plan: ' . $info['buyer'],
            $info['label'] . ': ' . money($principal) . ' over ' . $count . ' instalment' . ($count === 1 ? '' : 's')
            . ' of ' . money($monthly) . ', first due ' . date('j M Y', strtotime($firstDue)) . '.',
            $info['link'], [(int)$info['account_manager_id']]);
    }
    if ($cfg['client_new_plan']) {
        $text = 'Dear ' . finFirstName($info['buyer']) . ",\n\nYour finance plan" . ($info['car'] !== '' ? ' for your ' . $info['car'] : '')
              . ' is set up: ' . $count . ' instalment' . ($count === 1 ? '' : 's') . ' of ' . money($monthly)
              . ', the first due on ' . date('j M Y', strtotime($firstDue)) . ($end !== '' ? ' and the last on ' . $end : '') . '. '
              . 'Your plan reference is ' . ($info['reference'] ?: '#' . $info['id']) . '.'
              . "\n\nYou can follow every instalment and payment in your client portal, and we will remind you before each one falls due."
              . finSignOff();
        finNotifyClient($db, $info, 'finance_plan', 'Your finance plan is set up', $text, null,
                        BASE_URL . '/client/finance.php', true, 'See my finance plan');
    }
}

/** A registration-charges payment (crm/_charges.php, chargeAddPayment). */
function finAfterChargePayment(PDO $db, int $leadId, string $receipt, float $amount, string $paidOn, float $balance, int $paymentId): void
{
    $cfg = finNotifyConfig();
    try {
        $st = $db->prepare("SELECT l.id, l.name, l.phone, l.email, l.client_id, l.assigned_to,
                                   TRIM(CONCAT_WS(' ', c.year, c.make, c.model)) AS car
                              FROM crm_leads l LEFT JOIN cars c ON c.id = l.pinned_car_id WHERE l.id = ?");
        $st->execute([$leadId]);
        $l = $st->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) { $l = null; }
    if (!$l) return;
    $buyer = trim((string)$l['name']) ?: 'A buyer';
    $car   = trim((string)$l['car']);

    $text = 'Dear ' . finFirstName($buyer) . ",\n\nThank you. We have received your payment of " . money($amount)
          . ' towards the registration and charges' . ($car !== '' ? ' on your ' . $car : '') . ' (receipt ' . $receipt . ', '
          . date('j M Y', strtotime($paidOn)) . ').'
          . ($balance > 0.009 ? ' The balance on these charges is now ' . money($balance) . '.' : ' These charges are now paid in full.')
          . finSignOff();
    // The receipt page itself is for staff; the customer's own record of it is in their portal.
    finNotifyClient($db, ['client_id' => (int)$l['client_id'], 'phone' => $l['phone'], 'email' => $l['email']],
                    'payment', 'Payment received — thank you', $text, null,
                    BASE_URL . '/client/invoices.php?tab=payments', true, 'Open my client portal');

    if ($cfg['staff_payment']) {
        finNotifyStaff('cash', 'payment', 'Charges payment: ' . money($amount),
            $buyer . ($car !== '' ? ' · ' . $car : '') . ' paid ' . money($amount) . ' towards registration & charges (' . $receipt . '). '
            . ($balance > 0.009 ? 'Balance ' . money($balance) . '.' : 'Now paid in full.'),
            BASE_URL . '/modules/crm/view_lead.php?id=' . $leadId, [(int)$l['assigned_to']]);
    }
}

/** A payment taken at the till (modules/payments/add.php). The e-mail receipt is sent there. */
function finAfterTillPayment(PDO $db, int $clientId, int $paymentId, string $number, float $amount, string $method, string $for): void
{
    if (!finNotifyConfig()['client_till'] || $clientId <= 0) return;
    $client = finClientRow($db, $clientId);
    if (!$client) return;
    $text = 'Dear ' . finFirstName((string)$client['name']) . ",\n\nThank you. We have received your payment of " . money($amount)
          . ' (receipt ' . $number . ($method !== '' ? ', ' . strtoupper($method) : '') . ')' . ($for !== '' ? ' for ' . $for : '') . '.'
          . "\n\nYour receipt is in your client portal." . finSignOff();
    finNotifyClient($db, ['client_id' => $clientId], 'payment', 'Payment received — thank you', $text, null,
                    BASE_URL . '/modules/payments/print.php?id=' . $paymentId, false, 'View my receipt');
}

// ── Every morning ────────────────────────────────────────────────────────────

/**
 * The morning digest: once a day, from the first tick after the hour set.
 * Locked on the date in settings, so however many browsers tick it runs once.
 */
function finDailyDigest(PDO $db): void
{
    $cfg = finNotifyConfig();
    if (!$cfg['staff_digest']) return;
    try {
        $now = $db->query("SELECT CURDATE() AS d, HOUR(NOW()) AS h")->fetch(PDO::FETCH_ASSOC);
        if ((int)$now['h'] < $cfg['digest_hour']) return;
        $today = (string)$now['d'];
        $st = $db->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'fin_digest_day' AND setting_value <> ?");
        $st->execute([$today, $today]);
        if ($st->rowCount() === 0) {
            if ($db->query("SELECT 1 FROM settings WHERE setting_key = 'fin_digest_day'")->fetchColumn()) return;
            $ins = $db->prepare("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('fin_digest_day', ?)");
            $ins->execute([$today]);
            if ($ins->rowCount() === 0) return;
        }

        // Due today.
        $due = $db->query("SELECT COUNT(*) AS n, COALESCE(SUM(ci.amount - ci.amount_paid), 0) AS t
                             FROM credit_installments ci JOIN credit_agreements a ON a.id = ci.agreement_id
                            WHERE a.status IN ('active','defaulted') AND ci.due_date = CURDATE()
                              AND ci.amount - ci.amount_paid > 0.009")->fetch(PDO::FETCH_ASSOC);
        // Went overdue yesterday: due yesterday and still unpaid.
        $late = $db->query("SELECT a.id, a.reference, a.account_manager_id, ci.amount - ci.amount_paid AS owed,
                                   COALESCE(cl.name, l.name, a.ext_name) AS buyer
                              FROM credit_installments ci JOIN credit_agreements a ON a.id = ci.agreement_id
                         LEFT JOIN crm_leads l  ON l.id  = a.lead_id
                         LEFT JOIN clients  cl ON cl.id = COALESCE(a.client_id, l.client_id)
                             WHERE a.status IN ('active','defaulted') AND ci.due_date = CURDATE() - INTERVAL 1 DAY
                               AND ci.amount - ci.amount_paid > 0.009")->fetchAll(PDO::FETCH_ASSOC);
        // Past the last automatic reminder: only a phone call will do now.
        $calls = 0;
        if (function_exists('creditReminderConfig')) {
            $rc = creditReminderConfig();
            $after = 1 + $rc['every'] * max(1, $rc['max_overdue']);
            $q = $db->prepare("SELECT COUNT(DISTINCT a.id) FROM credit_agreements a JOIN credit_installments ci ON ci.agreement_id = a.id
                                WHERE a.status IN ('active','defaulted') AND ci.amount - ci.amount_paid > 0.009
                                  AND ci.due_date < CURDATE() - INTERVAL ? DAY");
            $q->execute([$after]);
            $calls = (int)$q->fetchColumn();
        }

        $lateTotal = array_sum(array_map(static fn($r) => (float)$r['owed'], $late));
        $parts = [];
        if ((int)$due['n'] > 0) $parts[] = (int)$due['n'] . ' instalment' . ((int)$due['n'] === 1 ? '' : 's') . ' due today (' . money((float)$due['t']) . ')';
        if ($late)              $parts[] = count($late) . ' went overdue yesterday (' . money($lateTotal) . ')';
        if ($calls > 0)         $parts[] = $calls . ' account' . ($calls === 1 ? '' : 's') . ' past the last reminder: they need a call';
        if ($parts) {
            // Everyone on the team, including whoever's browser happened to tick it.
            finNotifyStaff('team', $late || $calls ? 'warning' : 'info', 'Receivables today', implode(' · ', $parts) . '.',
                BASE_URL . '/modules/finance/receivables.php?year=all&standing=' . ($late || $calls ? 'overdue' : 'due_soon'), [], false);
        }

        // Each manager, their own accounts that went overdue.
        $byMgr = [];
        foreach ($late as $r) if ((int)$r['account_manager_id'] > 0) $byMgr[(int)$r['account_manager_id']][] = $r;
        foreach ($byMgr as $uid => $rows) {
            $names = array_map(static fn($r) => trim((string)$r['buyer']) . ' (' . money((float)$r['owed']) . ')', array_slice($rows, 0, 5));
            createNotification($uid, 'warning', count($rows) === 1 ? 'Your account went overdue' : count($rows) . ' of your accounts went overdue',
                implode(', ', $names) . (count($rows) > 5 ? ' and ' . (count($rows) - 5) . ' more' : '') . '.',
                BASE_URL . '/modules/finance/receivables.php?year=all&standing=overdue&manager=' . $uid);
        }
    } catch (\Throwable $e) {
        error_log('finDailyDigest: ' . $e->getMessage());
    }
}

} // function_exists('finNotifyConfig')
