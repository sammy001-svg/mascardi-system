<?php
/**
 * Telling a client something, on every channel the system has, and keeping a
 * record of it on their account.
 *
 * Four channels:
 *   portal    a message in their client portal inbox (client_notices). Always
 *             possible, and the copy that stays: they read it when they sign in.
 *   email     through the mailer, on the company letterhead, with a button to
 *             the document when there is one. Needs an address and SMTP.
 *   sms       through the SMS gateway. Needs a number and the gateway; it costs
 *             money per message, so automatic SMS is off until switched on.
 *   whatsapp  through the WhatsApp connection. Needs a number and a connection.
 *
 * Every attempt on every channel is written to client_notification_log, sent or
 * not and why, so the client's account shows exactly what they were told.
 *
 * Two ways in:
 *   cnSend()      a member of staff writing to a client from their account. Sent
 *                 there and then, so the screen can say what went.
 *   cnAutoEvent() the system's own messages (a reservation, a payment, an
 *                 invoice...), called from dispatchToClient(). The portal copy
 *                 is written at once; e-mail and SMS go after the page has been
 *                 sent, so nobody recording a deposit waits on a mail server.
 */

require_once __DIR__ . '/functions.php';

/** The log, made on first use like the rest of the schema. */
function cnSchema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS client_notification_log (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            client_id  INT NOT NULL,
            channel    VARCHAR(16) NOT NULL,
            event      VARCHAR(30) NULL,
            subject    VARCHAR(200) NULL,
            message    TEXT NULL,
            recipient  VARCHAR(190) NULL,
            status     VARCHAR(12) NOT NULL DEFAULT 'sent',
            error      VARCHAR(300) NULL,
            sent_by    INT NULL,
            notice_id  INT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_client (client_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (\Throwable $e) { error_log('cnSchema: ' . $e->getMessage()); }
}

/** [label, icon, colour] for a channel. */
function cnChannelMeta(): array
{
    return [
        'portal'   => ['Client portal', 'fa-bell', '#6366f1'],
        'email'    => ['E-mail', 'fa-envelope', '#0ea5e9'],
        'sms'      => ['SMS', 'fa-comment-sms', '#f59e0b'],
        'whatsapp' => ['WhatsApp', 'fab fa-whatsapp', '#16a34a'],
    ];
}

/**
 * Which channels can reach this client, and why not when one cannot.
 * @return array<string, array{ok:bool, to:string, why:string}>
 */
function cnChannels(array $client): array
{
    require_once __DIR__ . '/sms.php';
    require_once __DIR__ . '/whatsapp.php';
    $email = trim((string)($client['email'] ?? ''));
    $phone = trim((string)($client['phone'] ?? ''));
    $okMail = filter_var($email, FILTER_VALIDATE_EMAIL) && getSetting('smtp_from_email', '') !== '';
    $okPhone = $phone !== '' && smsNormalizePhone($phone) !== '';
    $portalLive = !empty($client['portal_enabled']) && !empty($client['portal_password']);
    return [
        'portal'   => ['ok' => true, 'to' => $portalLive ? 'Portal inbox' : 'Portal inbox (they have not activated it yet)', 'why' => ''],
        'email'    => ['ok' => (bool)$okMail, 'to' => $email,
                       'why' => $email === '' ? 'No e-mail address on file' : (!filter_var($email, FILTER_VALIDATE_EMAIL) ? 'The e-mail address is not valid' : 'E-mail (SMTP) is not set up')],
        'sms'      => ['ok' => $okPhone && smsEnabled(), 'to' => $phone,
                       'why' => !$okPhone ? 'No usable phone number' : 'SMS is not set up'],
        'whatsapp' => ['ok' => $okPhone && whatsappEnabled(), 'to' => $phone,
                       'why' => !$okPhone ? 'No usable phone number' : 'WhatsApp is not connected'],
    ];
}

function cnLog(PDO $db, int $clientId, string $channel, ?string $event, string $subject, string $message,
               string $to, string $status, string $error = '', ?int $by = null, ?int $noticeId = null): void
{
    cnSchema($db);
    try {
        $db->prepare("INSERT INTO client_notification_log (client_id, channel, event, subject, message, recipient, status, error, sent_by, notice_id)
                      VALUES (?,?,?,?,?,?,?,?,?,?)")
           ->execute([$clientId, $channel, $event, mb_substr($subject, 0, 200), $message, mb_substr($to, 0, 190),
                      $status, $error !== '' ? mb_substr($error, 0, 300) : null, $by, $noticeId]);
    } catch (\Throwable $e) { error_log('cnLog: ' . $e->getMessage()); }
}

/** The e-mail: the message on the letterhead, with a button to the document. */
function cnEmailHtml(string $subject, string $message, string $linkUrl = '', string $linkLabel = ''): string
{
    require_once __DIR__ . '/mailer.php';
    $body = '<p>' . nl2br(htmlspecialchars($message, ENT_QUOTES)) . '</p>';
    if ($linkUrl !== '') {
        $body .= '<p style="margin-top:22px"><a class="btn" href="' . htmlspecialchars($linkUrl, ENT_QUOTES) . '">'
               . htmlspecialchars(strtoupper($linkLabel !== '' ? $linkLabel : 'Open'), ENT_QUOTES) . '</a></p>';
    }
    return mailTemplate($subject, $body);
}

/**
 * Send one message to a client on the channels asked for, now.
 *
 * @param array $channels  any of portal, email, sms, whatsapp
 * @param array $opts      event, link_url, link_label, sent_by (user id)
 * @return array<string, array{ok:bool, error:string}>
 */
function cnSend(PDO $db, array $client, string $subject, string $message, array $channels, array $opts = []): array
{
    cnSchema($db);
    $cid   = (int)$client['id'];
    $event = $opts['event'] ?? 'manual';
    // sent_by => null on purpose means the system sent it, not whoever is signed in.
    $by    = array_key_exists('sent_by', $opts) ? ($opts['sent_by'] !== null ? (int)$opts['sent_by'] : null)
           : (function_exists('authUser') && authUser() ? (int)authUser()['id'] : null);
    $link  = (string)($opts['link_url'] ?? '');
    $avail = cnChannels($client);
    $out   = [];

    foreach (array_unique($channels) as $ch) {
        if (!isset($avail[$ch])) continue;
        if (!$avail[$ch]['ok']) {
            $out[$ch] = ['ok' => false, 'error' => $avail[$ch]['why']];
            cnLog($db, $cid, $ch, $event, $subject, $message, (string)$avail[$ch]['to'], 'skipped', $avail[$ch]['why'], $by);
            continue;
        }
        $r = ['ok' => false, 'error' => '']; $noticeId = null;
        try {
            switch ($ch) {
                case 'portal':
                    // sent_by holds a name (the column is text, and older notices
                    // carry the sender's name): the person, or the company for the
                    // system's own messages.
                    $who = $by && function_exists('authUser') && authUser() && (int)authUser()['id'] === $by
                         ? (string)authUser()['name'] : getSetting('company_name', 'Mascardi');
                    $db->prepare("INSERT INTO client_notices (client_id, subject, message, sent_by) VALUES (?,?,?,?)")
                       ->execute([$cid, mb_substr($subject, 0, 200), $message . ($link !== '' ? "\n\n" . $link : ''), mb_substr($who, 0, 100)]);
                    $noticeId = (int)$db->lastInsertId() ?: null;
                    $r = ['ok' => true, 'error' => ''];
                    break;
                case 'email':
                    require_once __DIR__ . '/mailer.php';
                    $m = sendMail((string)$client['email'], (string)$client['name'], $subject,
                                  cnEmailHtml($subject, $message, $link, (string)($opts['link_label'] ?? '')), 'client_notice', $cid);
                    $r = ['ok' => !empty($m['ok']), 'error' => (string)($m['error'] ?? '')];
                    break;
                case 'sms':
                    require_once __DIR__ . '/sms.php';
                    $text = $subject !== '' && stripos($message, $subject) === false ? $subject . ': ' . $message : $message;
                    $s = sendSms((string)$client['phone'], mb_substr($text . ($link !== '' ? ' ' . $link : ''), 0, 600), 'client_notice', $cid);
                    $r = ['ok' => !empty($s['ok']), 'error' => (string)($s['error'] ?? '')];
                    break;
                case 'whatsapp':
                    require_once __DIR__ . '/whatsapp.php';
                    // The event names what this is about, which picks the WhatsApp template
                    // when the customer is outside the 24-hour window.
                    $w = sendWhatsApp((string)$client['phone'], ($subject !== '' ? '*' . $subject . "*\n\n" : '') . $message . ($link !== '' ? "\n\n" . $link : ''),
                                      $event !== 'manual' ? $event : 'client_notice', $cid);
                    $r = ['ok' => !empty($w['ok']), 'error' => (string)($w['error'] ?? '')];
                    break;
            }
        } catch (\Throwable $e) {
            $r = ['ok' => false, 'error' => $e->getMessage()];
        }
        $out[$ch] = $r;
        cnLog($db, $cid, $ch, $event, $subject, $message, (string)$avail[$ch]['to'], $r['ok'] ? 'sent' : 'failed', $r['error'], $by, $noticeId);
    }
    return $out;
}

/** The client a phone number belongs to, compared on its last nine digits. */
function cnClientByPhone(PDO $db, string $phone): ?array
{
    $d = preg_replace('/\D+/', '', $phone) ?? '';
    if (strlen($d) < 9) return null;
    try {
        $st = $db->prepare("SELECT * FROM clients
                             WHERE RIGHT(REPLACE(REPLACE(REPLACE(REPLACE(phone,' ',''),'-',''),'+',''),'(',''), 9) = ?
                          ORDER BY (status = 'active') DESC, id ASC LIMIT 1");
        $st->execute([substr($d, -9)]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (\Throwable $e) {
        return null;
    }
}

/** What a system message is called in the client's inbox and e-mail. */
function cnEventSubject(string $event): string
{
    return [
        'reservation' => 'Your car is reserved',
        'deposit'     => 'Payment received — thank you',
        'quotation'   => 'Your quotation',
        'invoice'     => 'Your invoice',
        'booking'     => 'Your service booking',
        'delivery'    => 'Congratulations on your new car',
    ][$event] ?? 'A message from ' . getSetting('company_name', 'us');
}

/** Whether a channel is on for the system's own messages to clients. */
function cnAutoOn(string $channel): bool
{
    $default = ['portal' => '1', 'email' => '1', 'sms' => '0'][$channel] ?? '0';
    return getSetting('client_channel_' . $channel, $default) === '1';
}

/** Work to do once the page has gone to the browser. */
function cnDefer(callable $work): void
{
    static $queue = null;
    if ($queue === null) {
        $queue = new \ArrayObject();
        register_shutdown_function(static function () use ($queue): void {
            if (!count($queue)) return;
            if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
            @ignore_user_abort(true);
            foreach ($queue as $w) { try { $w(); } catch (\Throwable $e) { error_log('cnDefer: ' . $e->getMessage()); } }
        });
    }
    $queue->append($work);
}

/**
 * A system message to a client (from dispatchToClient): the WhatsApp result is
 * recorded, the portal copy written, and e-mail and SMS queued for after the
 * page, on the channels switched on in Settings › Messaging.
 */
function cnAutoEvent(string $phone, string $event, string $text, string $link, ?bool $waOk, string $waErr = ''): void
{
    if ($event === 'lead_followup') return;     // a chase to a lead, not a client's account message
    try {
        $db = getDB();
        $client = cnClientByPhone($db, $phone);
        if (!$client) return;
        cnSchema($db);
        $cid     = (int)$client['id'];
        $subject = cnEventSubject($event);
        if ($waOk !== null) {
            cnLog($db, $cid, 'whatsapp', $event, $subject, $text, $phone, $waOk ? 'sent' : 'failed', $waErr);
        }
        if (cnAutoOn('portal')) cnSend($db, $client, $subject, $text, ['portal'], ['event' => $event, 'link_url' => $link, 'sent_by' => null]);
        $later = array_values(array_filter(['email', 'sms'], static fn($c) => cnAutoOn($c)));
        if ($later) {
            cnDefer(static function () use ($client, $subject, $text, $later, $event, $link): void {
                cnSend(getDB(), $client, $subject, $text, $later, ['event' => $event, 'link_url' => $link, 'link_label' => 'Open the document', 'sent_by' => null]);
            });
        }
    } catch (\Throwable $e) {
        error_log('cnAutoEvent: ' . $e->getMessage());
    }
}

/** A client's notification history, newest first. */
function cnHistory(PDO $db, int $clientId, int $limit = 100): array
{
    cnSchema($db);
    try {
        $st = $db->prepare("SELECT l.*, u.name AS sender, n.is_read
                              FROM client_notification_log l
                         LEFT JOIN users u ON u.id = l.sent_by
                         LEFT JOIN client_notices n ON n.id = l.notice_id
                             WHERE l.client_id = ? ORDER BY l.created_at DESC, l.id DESC LIMIT " . (int)$limit);
        $st->execute([$clientId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return [];
    }
}
