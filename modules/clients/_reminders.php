<?php
/**
 * Automatic reminders to clients.
 *
 * Three kinds, each switched on in Settings › Messaging › Client reminders:
 *
 *   invoice    a workshop invoice with money still to pay: a few days before it
 *              falls due, on the day, and while it is late (every N days, at
 *              most M times; after that a person has to pick the phone up).
 *              An invoice with no due date is taken as due 30 days after it was
 *              raised, the same default the invoice form uses.
 *   service    a car whose last completed service with us was N months ago, and
 *              that has no booking open: once per service cycle.
 *   statement  once a month, on the day picked: last month's statement by
 *              e-mail to every client with a balance.
 *
 * Finance-plan instalments have their own reminders (modules/finance), so they
 * are left alone here.
 *
 * Channels: the client's portal inbox, e-mail and SMS as switched on under
 * "Where else the customer hears it", and WhatsApp when it is connected.
 *
 * Every reminder is written to client_auto_reminders before the next one is
 * considered, so each goes once: running the sweep again sends nothing new.
 * Messages only go out in the daytime (08:00–19:00 by default). Nothing is
 * caught up: an invoice found months late on the first run gets the reminder
 * for where it stands now, or none if it is past the last one.
 *
 * The sweep rides on the notification poll (crHeartbeat), like the finance
 * reminders, so it runs whenever somebody is signed in; cron_reminders.php runs
 * it on a schedule for the days nobody is.
 */

require_once __DIR__ . '/_register.php';
require_once __DIR__ . '/../../includes/dispatch.php';

if (!function_exists('crConfig')) {

function crConfig(): array
{
    $n = static fn(string $k, int $d, int $lo, int $hi) => max($lo, min($hi, (int)getSetting($k, (string)$d)));
    return [
        'invoice'    => getSetting('client_auto_invoice', '0') === '1',
        'inv_before' => $n('client_auto_invoice_before', 3, 0, 14),
        'inv_on_due' => getSetting('client_auto_invoice_on_due', '1') === '1',
        'inv_every'  => $n('client_auto_invoice_every', 7, 1, 30),
        'inv_max'    => $n('client_auto_invoice_max', 3, 0, 6),
        'service'    => getSetting('client_auto_service', '0') === '1',
        'svc_months' => $n('client_auto_service_months', 6, 2, 24),
        'statement'  => getSetting('client_auto_statement', '0') === '1',
        'stmt_day'   => $n('client_auto_statement_day', 1, 1, 28),
        'stmt_min'   => max(1, (int)getSetting('client_auto_statement_min', '1')),
        'whatsapp'   => getSetting('client_auto_whatsapp', '1') === '1',
        'from_hour'  => $n('client_auto_from_hour', 8, 0, 23),
        'to_hour'    => $n('client_auto_to_hour', 19, 1, 24),
    ];
}

/** The channels reminders go on. */
function crChannels(array $cfg): array
{
    require_once __DIR__ . '/../../includes/whatsapp.php';
    $ch = array_values(array_filter(['portal', 'email', 'sms'], static fn($c) => cnAutoOn($c)));
    if ($cfg['whatsapp'] && whatsappEnabled()) $ch[] = 'whatsapp';
    return $ch;
}

function crSchema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS client_auto_reminders (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            client_id  INT NOT NULL,
            kind       VARCHAR(16) NOT NULL,
            ref_id     BIGINT NOT NULL,
            stage      VARCHAR(40) NOT NULL,
            status     VARCHAR(12) NOT NULL DEFAULT 'sent',
            detail     VARCHAR(255) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_reminder (kind, ref_id, stage),
            INDEX idx_client (client_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (\Throwable $e) { error_log('crSchema: ' . $e->getMessage()); }
}

/** Claims a reminder before it is sent: false if it was already sent (or claimed). */
function crClaim(PDO $db, int $clientId, string $kind, int $ref, string $stage): bool
{
    try {
        $st = $db->prepare("INSERT IGNORE INTO client_auto_reminders (client_id, kind, ref_id, stage, status) VALUES (?,?,?,?, 'sending')");
        $st->execute([$clientId, $kind, $ref, $stage]);
        return $st->rowCount() === 1;
    } catch (\Throwable $e) {
        error_log('crClaim: ' . $e->getMessage());
        return false;
    }
}

function crFinish(PDO $db, string $kind, int $ref, string $stage, string $status, string $detail = ''): void
{
    try {
        $db->prepare("UPDATE client_auto_reminders SET status = ?, detail = ? WHERE kind = ? AND ref_id = ? AND stage = ?")
           ->execute([$status, mb_substr($detail, 0, 255), $kind, $ref, $stage]);
    } catch (\Throwable $e) {}
}

/** Whether it is the daytime, by the database's clock. */
function crInHours(PDO $db, array $cfg): bool
{
    $h = (int)cpVal($db, "SELECT HOUR(NOW())", [], (int)date('G'));
    return $h >= $cfg['from_hour'] && $h < $cfg['to_hour'];
}

/** The client an invoice belongs to: its id, or the same name with the same phone or e-mail. */
function crInvoiceClient(PDO $db, array $i): ?array
{
    if ((int)$i['client_id'] > 0) return cpRow($db, "SELECT * FROM clients WHERE id = ?", [(int)$i['client_id']]);
    $name = caNorm($i['customer_name']);
    if ($name === '') return null;
    foreach (cpRows($db, "SELECT * FROM clients WHERE LOWER(TRIM(name)) = ?", [$name]) as $c) {
        if ((caPhone($c['phone']) !== '' && caPhone($c['phone']) === caPhone($i['customer_phone']))
            || (caNorm($c['email']) !== '' && caNorm($c['email']) === caNorm($i['customer_email']))) return $c;
    }
    return null;
}

/**
 * What the sweep would send now, without sending anything.
 * @return array<int, array{kind:string, client:array, ref:int, stage:string, subject:string, message:string,
 *                          link:string, link_label:string, what:string, extra:array}>
 */
function crPlan(PDO $db, ?array $cfg = null): array
{
    $cfg   = $cfg ?? crConfig();
    crSchema($db);
    $today = (string)cpVal($db, "SELECT CURDATE()", [], date('Y-m-d'));
    $co    = (string)getSetting('company_name', 'Mascardi');
    $portal = BASE_URL . '/client/login.php';
    $sign  = "\n\nKind regards,\n" . $co;
    $done  = [];
    foreach (cpRows($db, "SELECT kind, ref_id, stage FROM client_auto_reminders") as $r) $done[$r['kind'] . '|' . $r['ref_id'] . '|' . $r['stage']] = true;
    $out = [];

    // ── Invoices ─────────────────────────────────────────────────────────
    if ($cfg['invoice']) {
        $paidOn = [];
        foreach (cpRows($db, "SELECT invoice_id, SUM(amount) AS t FROM payments WHERE invoice_id > 0 AND (status IS NULL OR status IN ('','confirmed')) GROUP BY invoice_id") as $r) $paidOn[(int)$r['invoice_id']] = (float)$r['t'];
        $lastOver = 1 + $cfg['inv_max'] * $cfg['inv_every'];
        foreach (cpRows($db, "SELECT i.*, c.make, c.model, c.year, c.registration_number,
                                     COALESCE(i.due_date, DATE_ADD(i.date, INTERVAL 30 DAY)) AS due_on,
                                     DATEDIFF(COALESCE(i.due_date, DATE_ADD(i.date, INTERVAL 30 DAY)), CURDATE()) AS days_until
                                FROM invoices i LEFT JOIN cars c ON c.id = i.car_id
                               WHERE i.status IN ('unpaid','partial') AND i.total > 0") as $i) {
            $left = (float)$i['total'] - max((float)$i['amount_paid'], $paidOn[(int)$i['id']] ?? 0);
            if ($left <= 0.5) continue;
            $d = (int)$i['days_until'];
            if ($d >= 1 && $d <= $cfg['inv_before'])  $stage = 'before';
            elseif ($d === 0 && $cfg['inv_on_due'])   $stage = 'due';
            elseif ($d < 0 && $cfg['inv_max'] > 0 && -$d <= $lastOver + 13) {
                $nth = min($cfg['inv_max'], 1 + intdiv(-$d - 1, $cfg['inv_every']));
                $stage = 'over' . $nth;
            } else continue;
            if (isset($done['invoice|' . $i['id'] . '|' . $stage])) continue;
            $client = crInvoiceClient($db, $i);
            if (!$client) continue;
            $first = cpFirstName((string)$client['name']);
            $car   = cpCarName($i);
            $due   = date('j M Y', strtotime((string)$i['due_on']));
            $what  = 'invoice ' . $i['invoice_number'] . ($car !== '' ? ' for your ' . $car : '');
            [$subject, $line] = match (true) {
                $stage === 'before' => ['Your invoice ' . $i['invoice_number'] . ' is due on ' . $due,
                                        "This is a friendly reminder that {$what} is due on {$due}, with " . money($left) . " to pay."],
                $stage === 'due'    => ['Your invoice ' . $i['invoice_number'] . ' is due today',
                                        "A reminder that {$what} is due today, with " . money($left) . " to pay."],
                default             => ['Your invoice ' . $i['invoice_number'] . ' is overdue',
                                        "Our records show that {$what} was due on {$due}, and " . money($left) . " is still unpaid."],
            };
            $link = dispatchDocLink('invoice', (int)$i['id'], (int)$client['id'], 30) ?: $portal;
            $out[] = ['kind' => 'invoice', 'client' => $client, 'ref' => (int)$i['id'], 'stage' => $stage, 'subject' => $subject,
                      'message' => "Dear {$first},\n\n{$line}\n\nIf you have already paid, thank you, and please ignore this message. If anything is unclear, just reply and we will help." . $sign,
                      'link' => $link, 'link_label' => $link === $portal ? 'Open my client portal' : 'View the invoice', 'event' => 'invoice_due',
                      'what' => 'Invoice ' . $i['invoice_number'] . ' · ' . ($stage === 'before' ? 'due in ' . $d . ' day' . ($d === 1 ? '' : 's') : ($stage === 'due' ? 'due today' : (-$d) . ' days overdue')) . ' · ' . money($left)];
        }
    }

    // ── Service due ──────────────────────────────────────────────────────
    if ($cfg['service']) {
        $m = $cfg['svc_months'];
        foreach (cpRows($db, "SELECT c.id, c.make, c.model, c.year, c.registration_number,
                                     COALESCE(NULLIF(c.client_id, 0), c.service_client_id) AS cid,
                                     (SELECT MAX(COALESCE(b.preferred_date, b.booking_date, DATE(b.created_at))) FROM service_bookings b
                                       WHERE b.car_id = c.id AND b.status = 'completed') AS last_svc,
                                     (SELECT COUNT(*) FROM service_bookings b WHERE b.car_id = c.id AND b.status IN ('pending','confirmed','accepted','in_progress')) AS open_bk
                                FROM cars c
                               WHERE (c.client_id > 0 OR c.service_client_id > 0)
                              HAVING last_svc IS NOT NULL AND open_bk = 0
                                 AND last_svc <= DATE_SUB(CURDATE(), INTERVAL $m MONTH)
                                 AND last_svc >  DATE_SUB(CURDATE(), INTERVAL " . ($m + 12) . " MONTH)") as $c) {
            $stage = 'svc-' . $c['last_svc'];
            if (isset($done['service|' . $c['id'] . '|' . $stage])) continue;
            $client = cpRow($db, "SELECT * FROM clients WHERE id = ?", [(int)$c['cid']]);
            if (!$client || ($client['status'] ?? 'active') !== 'active') continue;
            $months = max($m, (int)round((strtotime($today) - strtotime((string)$c['last_svc'])) / (86400 * 30.44)));
            $car = cpCarName($c) ?: 'car';
            $reg = $c['registration_number'] ? ' (' . $c['registration_number'] . ')' : '';
            $out[] = ['kind' => 'service', 'client' => $client, 'ref' => (int)$c['id'], 'stage' => $stage,
                      'subject' => 'Your ' . $car . ' is due for a service',
                      'message' => 'Dear ' . cpFirstName((string)$client['name']) . ",\n\nIt has been about {$months} months since your {$car}{$reg} was last serviced with us, on "
                                 . date('j M Y', strtotime((string)$c['last_svc'])) . ". A regular service keeps it safe, reliable and worth more when you sell it.\n\n"
                                 . "Reply to this message to book a time, or book it yourself in your client portal." . $sign,
                      'link' => BASE_URL . '/client/bookings.php', 'link_label' => 'Book a service', 'event' => 'service_due',
                      'what' => $car . $reg . ' · last service ' . date('j M Y', strtotime((string)$c['last_svc']))];
        }
    }

    // ── Monthly statement ────────────────────────────────────────────────
    if ($cfg['statement'] && (int)substr($today, 8, 2) >= $cfg['stmt_day']) {
        $from  = date('Y-m-01', strtotime(substr($today, 0, 7) . '-01 -1 month'));
        $to    = date('Y-m-t', strtotime($from));
        $stage = 'stmt-' . substr($from, 0, 7);
        foreach (caRegister($db) as $r) {
            if ($r['owed'] < $cfg['stmt_min'] || isset($done['statement|' . $r['id'] . '|' . $stage])) continue;
            if (!filter_var(trim($r['email']), FILTER_VALIDATE_EMAIL) || $r['status'] !== 'active') continue;
            $client = cpRow($db, "SELECT * FROM clients WHERE id = ?", [$r['id']]);
            if (!$client) continue;
            $out[] = ['kind' => 'statement', 'client' => $client, 'ref' => (int)$r['id'], 'stage' => $stage,
                      'subject' => 'Your statement for ' . date('F Y', strtotime($from)), 'message' => '', 'link' => '', 'link_label' => '', 'event' => 'monthly_statement',
                      'what' => 'Statement for ' . date('F Y', strtotime($from)) . ' · owes ' . money($r['owed']), 'from' => $from, 'to' => $to, 'owed' => $r['owed']];
        }
    }
    return $out;
}

/**
 * Sends what is due, up to $limit messages.
 * @return array{planned:int, sent:int, failed:int, skipped:int, items:array}
 */
function crSweep(PDO $db, int $limit = 20, bool $dry = false, bool $ignoreHours = false): array
{
    $cfg = crConfig();
    $res = ['planned' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'items' => [], 'quiet' => false];
    if (!$cfg['invoice'] && !$cfg['service'] && !$cfg['statement']) return $res;
    if (!$ignoreHours && !crInHours($db, $cfg)) { $res['quiet'] = true; return $res; }
    $plan = crPlan($db, $cfg);
    $res['planned'] = count($plan);
    if ($dry) { $res['items'] = $plan; return $res; }
    $channels = crChannels($cfg);
    foreach ($plan as $p) {
        if ($res['sent'] + $res['failed'] >= $limit) break;
        $cid = (int)$p['client']['id'];
        if (!crClaim($db, $cid, $p['kind'], $p['ref'], $p['stage'])) { $res['skipped']++; continue; }
        try {
            if ($p['kind'] === 'statement') {
                $r  = caEmailStatement($db, $p['client'], $p['from'], $p['to'], null, null, 'monthly_statement');
                $ok = $r['ok'];
                $detail = $ok ? 'e-mailed to ' . $r['to'] : $r['error'];
                if ($ok && in_array('portal', $channels, true)) {
                    cnSend($db, $p['client'], $p['subject'], 'Dear ' . cpFirstName((string)$p['client']['name']) . ",\n\nYour statement for "
                        . date('F Y', strtotime($p['from'])) . ' has been sent to your e-mail. Your balance with us is ' . money((float)$p['owed'])
                        . ". You can see every invoice and payment here in your portal.", ['portal'], ['event' => 'monthly_statement', 'sent_by' => null]);
                }
            } else {
                $r  = cnSend($db, $p['client'], $p['subject'], $p['message'], $channels,
                             ['event' => $p['event'], 'sent_by' => null, 'link_url' => $p['link'], 'link_label' => $p['link_label']]);
                $okCh = array_keys(array_filter($r, static fn($x) => $x['ok']));
                $ok = (bool)$okCh;
                $detail = $ok ? 'sent by ' . implode(', ', $okCh) : implode('; ', array_unique(array_map(static fn($x) => $x['error'], $r)));
            }
        } catch (\Throwable $e) {
            $ok = false; $detail = $e->getMessage();
        }
        crFinish($db, $p['kind'], $p['ref'], $p['stage'], $ok ? 'sent' : 'failed', (string)$detail);
        $ok ? $res['sent']++ : $res['failed']++;
        $res['items'][] = $p + ['ok' => $ok, 'detail' => $detail];
    }
    return $res;
}

/**
 * The sweep, from the notification poll: at most once every few minutes for
 * the whole yard (a lock in settings), a few messages at a time.
 */
function crHeartbeat(PDO $db, int $everySeconds = 600): void
{
    $cfg = crConfig();
    if (!$cfg['invoice'] && !$cfg['service'] && !$cfg['statement']) return;
    try {
        $st = $db->prepare("UPDATE settings SET setting_value = UNIX_TIMESTAMP()
                             WHERE setting_key = 'client_auto_last_sweep' AND setting_value < (UNIX_TIMESTAMP() - ?)");
        $st->execute([max(60, $everySeconds)]);
        if ($st->rowCount() === 0) {
            if ($db->query("SELECT 1 FROM settings WHERE setting_key = 'client_auto_last_sweep'")->fetchColumn()) return;
            $db->exec("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('client_auto_last_sweep', UNIX_TIMESTAMP())");
        }
    } catch (\Throwable $e) {
        error_log('crHeartbeat lock: ' . $e->getMessage());
        return;
    }
    try { crSweep($db, 5); }
    catch (\Throwable $e) { error_log('crHeartbeat: ' . $e->getMessage()); }
}

/** The latest automatic reminders, newest first, for the settings page. */
function crRecent(PDO $db, int $limit = 30): array
{
    crSchema($db);
    return cpRows($db, "SELECT r.*, c.name FROM client_auto_reminders r LEFT JOIN clients c ON c.id = r.client_id
                         ORDER BY r.created_at DESC, r.id DESC LIMIT " . (int)$limit);
}

} // function_exists('crConfig')
