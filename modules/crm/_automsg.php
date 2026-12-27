<?php
/**
 * Karl's automatic messages to leads, on WhatsApp and by e-mail.
 *
 * Customer Relations were not keeping leads warm, so the system does it:
 *
 *   welcome   once, a day after a lead is entered (any stage but Lost):
 *             "Thank you very much for visiting Mascardi. ..."
 *   checkin   every 14 days while a lead is Hot, Lukewarm or Cold:
 *             "Hi there, this is Karl with Mascardi. ..."
 *
 * WhatsApp goes through the yard's own connection, so every message sits in the
 * customer's thread in the inbox where whoever answers can see it; e-mail goes
 * through the system's mail settings, on the company letterhead. Each one is
 * written on the lead's timeline as Karl's, with no person's name on it, so the
 * compliance figures still show what Customer Relations themselves did.
 *
 * What keeps it from becoming a nuisance, or a risk to the WhatsApp number:
 *   · off until a manager switches it on (Sales & CRM › Automatic Messages);
 *   · only inside the sending hours, and not on Sundays unless allowed;
 *   · a daily cap, sent a few at a time, spaced out on the WhatsApp Web bridge;
 *   · never twice: each message is claimed in the database before it is sent,
 *     and a failure is tried again at most twice, a day apart;
 *   · never two automatic messages to one lead within three days;
 *   · held back while a WhatsApp conversation with the lead is live (a message
 *     either way in the last two days), so Karl does not cut into a chat;
 *   · a lead who replies STOP on WhatsApp, follows the e-mail's unsubscribe
 *     link, or is switched off on their page, hears nothing more;
 *   · the welcome only for leads entered since it was switched on, never for a
 *     spreadsheet import, and not at all once more than a week late.
 *
 * Started by scripts/cron/crm_auto_messages.php on a schedule, and by the
 * browsers of the people using the system (footer.php → api/auto_messages_tick.php)
 * every few minutes, so it runs with no scheduler set up. Dates are the
 * database's (Nairobi); PHP's clock is not used for any of them.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/mailer.php';
require_once __DIR__ . '/../../includes/whatsapp.php';

if (!defined('AM_ATTEMPTS')) {
    /** The stages that get the regular check-in. */
    define('AM_STAGES', ['hot' => 'Hot', 'lukewarm' => 'Lukewarm', 'cold' => 'Cold']);
    /** Tries per message before it is given up on. */
    define('AM_ATTEMPTS', 3);
}

if (!function_exists('amSettings')) {

/** The wording, as the yard wrote it. */
function amDefaults(): array
{
    return [
        'welcome_text'    => 'Thank you very much for visiting Mascardi. We hope you enjoyed your visit. Please let us know if you '
                           . 'require any other information at this point and we are looking forward to getting you driving your '
                           . 'new Mascardi very soon.',
        'welcome_subject' => 'Thank you for visiting Mascardi',
        'checkin_text'    => 'Hi there, this is Karl with Mascardi. We have some pretty cool new options just in and would love to '
                           . 'have you over to check them out. Please let me know if you would be interested in scheduling an '
                           . 'appointment and we can show you our new cars over a coffee at either our Spring Valley or Lavington '
                           . "showroom. Do also check us out on Kenya's most transparent car website: www.mascardi.co.ke",
        'checkin_subject' => 'New arrivals at Mascardi',
        'optout_text'     => 'Reply STOP if you would rather not receive these messages.',
    ];
}

/** How it is set up. Every key is crm_auto_* in settings. */
function amSettings(): array
{
    $d   = amDefaults();
    $get = static fn(string $k, string $def = ''): string => (string)getSetting('crm_auto_' . $k, $def);
    $int = static function (string $k, int $def, int $min, int $max) use ($get): int {
        $v = trim($get($k));
        return $v === '' ? $def : max($min, min($max, (int)$v));
    };
    $txt = static function (string $k) use ($get, $d): string {
        $v = trim($get($k));
        return $v !== '' ? $v : $d[$k];
    };
    return [
        'enabled'  => $get('enabled', '0') === '1',
        'wa'       => $get('wa', '1') === '1',
        'email'    => $get('email', '1') === '1',
        'welcome'  => $get('welcome_on', '1') === '1',
        'checkin'  => $get('checkin_on', '1') === '1',
        'days'     => $int('checkin_days', 14, 7, 90),
        'from'     => $int('hours_from', 8, 0, 23),
        'to'       => $int('hours_to', 19, 1, 24),
        'sundays'  => $get('sundays', '0') === '1',
        'cap'      => $int('daily_cap', 60, 1, 500),
        'optout'   => $get('optout_line', '1') === '1',
        'since'    => trim($get('since')),
        'welcome_text'    => $txt('welcome_text'),
        'welcome_subject' => $txt('welcome_subject'),
        'checkin_text'    => $txt('checkin_text'),
        'checkin_subject' => $txt('checkin_subject'),
        'optout_text'     => $txt('optout_text'),
    ];
}

/** Saves one setting, past getSetting()'s cache. */
function amPut(PDO $db, string $key, string $value): void
{
    try {
        $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?, ?)
                      ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$key, $value]);
    } catch (\Throwable $e) { error_log('amPut: ' . $e->getMessage()); }
}

/** Reads one setting fresh from the database. */
function amGet(PDO $db, string $key): string
{
    try {
        $st = $db->prepare("SELECT setting_value FROM settings WHERE setting_key = ?");
        $st->execute([$key]);
        return (string)($st->fetchColumn() ?: '');
    } catch (\Throwable $e) { return ''; }
}

function amSchema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    foreach ([
        "CREATE TABLE IF NOT EXISTS crm_auto_messages (
            id            INT AUTO_INCREMENT PRIMARY KEY,
            lead_id       INT          NOT NULL,
            kind          VARCHAR(12)  NOT NULL,
            seq           INT          NOT NULL DEFAULT 1,
            status        VARCHAR(12)  NOT NULL DEFAULT 'sending',
            whatsapp      VARCHAR(10)  NOT NULL DEFAULT 'none',
            email         VARCHAR(10)  NOT NULL DEFAULT 'none',
            wa_message_id INT          NULL,
            error         VARCHAR(255) NULL,
            attempts      TINYINT      NOT NULL DEFAULT 0,
            created_at    DATETIME     NOT NULL,
            updated_at    DATETIME     NOT NULL,
            done_at       DATETIME     NULL,
            UNIQUE KEY uq_am (lead_id, kind, seq),
            KEY idx_am_done (status, done_at),
            KEY idx_am_lead (lead_id, kind)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "ALTER TABLE crm_leads ADD COLUMN auto_msg_optout TINYINT(1) NOT NULL DEFAULT 0",
        "ALTER TABLE crm_leads ADD COLUMN auto_msg_optout_at DATETIME NULL DEFAULT NULL",
        "ALTER TABLE crm_leads ADD COLUMN auto_msg_optout_by VARCHAR(60) NULL DEFAULT NULL",
        // import_leads.php adds this on first use; the welcome needs it to exist.
        "ALTER TABLE crm_leads ADD COLUMN import_batch VARCHAR(36) NULL",
    ] as $sql) { try { $db->exec($sql); } catch (\Throwable $_) {} }
}

/** The database's clock. */
function amClock(PDO $db): array
{
    try {
        $r = $db->query("SELECT NOW() n, CURDATE() d, HOUR(NOW()) h, DAYOFWEEK(NOW()) w")->fetch(PDO::FETCH_ASSOC);
        return ['now' => (string)$r['n'], 'today' => (string)$r['d'], 'hour' => (int)$r['h'], 'sunday' => (int)$r['w'] === 1];
    } catch (\Throwable $e) {
        return ['now' => date('Y-m-d H:i:s'), 'today' => date('Y-m-d'), 'hour' => (int)date('G'), 'sunday' => (int)date('w') === 0];
    }
}

function amInHours(array $S, array $clock): bool
{
    if ($clock['sunday'] && !$S['sundays']) return false;
    return $clock['hour'] >= $S['from'] && $clock['hour'] < $S['to'];
}

/** The channels that can actually carry a message right now. */
function amChannels(array $S): array
{
    return [
        'wa'    => $S['wa'] && waConfigured(),
        'email' => $S['email'] && trim((string)getSetting('smtp_from_email', '')) !== '',
    ];
}

/* ── Links in e-mails ─────────────────────────────────────────────────────── */

/** Whether an address can be reached from outside the office. */
function amIsPublicBase(string $url): bool
{
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if ($host === '' || $host === 'localhost' || str_ends_with($host, '.local') || str_ends_with($host, '.localhost')) return false;
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return (bool)filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }
    return str_contains($host, '.');
}

/**
 * The system's address as customers can reach it, for the unsubscribe link and
 * the logo in e-mails. Set on the Automatic Messages page, or learnt the first
 * time somebody uses the system at a public address. '' while unknown: a link to
 * localhost in a customer's inbox is worse than none.
 */
function amPublicUrl(): string
{
    $set = rtrim(trim((string)getSetting('crm_auto_public_url', '')), '/');
    if ($set !== '') return $set;
    if (defined('BASE_URL') && amIsPublicBase(BASE_URL)) {
        $url = rtrim(BASE_URL, '/');
        amPut(getDB(), 'crm_auto_public_url', $url);
        return $url;
    }
    return '';
}

/** This install's own key for signing unsubscribe links, made on first use. */
function amSecret(PDO $db): string
{
    $s = amGet($db, 'crm_auto_secret');
    if ($s !== '') return $s;
    try {
        $db->prepare("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('crm_auto_secret', ?)")
           ->execute([bin2hex(random_bytes(24))]);
    } catch (\Throwable $_) {}
    return amGet($db, 'crm_auto_secret');
}

function amToken(PDO $db, int $leadId): string
{
    return substr(hash_hmac('sha256', 'crm-auto-optout.' . $leadId, amSecret($db)), 0, 32);
}

function amVerify(PDO $db, int $leadId, string $token): bool
{
    return $leadId > 0 && $token !== '' && hash_equals(amToken($db, $leadId), $token);
}

function amUnsubscribeUrl(PDO $db, int $leadId): string
{
    $base = amPublicUrl();
    return $base === '' ? '' : $base . '/modules/crm/unsubscribe.php?l=' . $leadId . '&t=' . amToken($db, $leadId);
}

/* ── The words ────────────────────────────────────────────────────────────── */

/** {first_name}, {name}, {agent} and {company} filled in. */
function amFill(string $text, array $lead): string
{
    $name  = trim((string)($lead['name'] ?? ''));
    $first = $name !== '' ? (string)(preg_split('/\s+/', $name)[0] ?? '') : '';
    return strtr($text, [
        '{first_name}' => $first !== '' ? $first : 'there',
        '{name}'       => $name !== '' ? $name : 'there',
        '{agent}'      => trim((string)($lead['agent_name'] ?? '')) ?: 'the Mascardi team',
        '{company}'    => (string)getSetting('company_name', 'Mascardi'),
    ]);
}

/** What goes on WhatsApp. The check-in carries the opt-out line; it is the promotional one. */
function amWhatsAppText(array $S, string $kind, array $lead): string
{
    $t = amFill($S[$kind . '_text'], $lead);
    if ($kind === 'checkin' && $S['optout'] && trim($S['optout_text']) !== '') $t .= "\n\n" . trim($S['optout_text']);
    return $t;
}

/** The e-mail: the message on the company letterhead, signed by Karl, with a way out. */
function amEmailHtml(string $subject, string $text, string $unsubUrl): string
{
    $h    = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $co   = (string)getSetting('company_name', 'Mascardi');
    $cc   = function_exists('companyContact') ? companyContact() : ['phone' => '', 'email' => ''];
    $addr = trim((string)getSetting('company_address', ''));
    $web  = trim((string)getSetting('company_website', ''));
    $base = amPublicUrl();
    $logo = '';
    if ($base !== '' && function_exists('companyLogo')) {
        $l = companyLogo();
        if (!empty($l['exists'])) $logo = $base . '/assets/images/' . rawurlencode(basename((string)$l['file']));
    }

    $paras = '';
    foreach (preg_split("/\n\s*\n/", trim($text)) ?: [] as $p) {
        $p = nl2br($h(trim($p)));
        $p = preg_replace_callback('~\b((?:https?://|www\.)[^\s<]+[^\s<.,;:!?)])~i', static function (array $m): string {
            $href = stripos($m[1], 'http') === 0 ? $m[1] : 'https://' . $m[1];
            return '<a href="' . $href . '" style="color:#7b1d30;font-weight:bold;text-decoration:none">' . $m[1] . '</a>';
        }, $p);
        $paras .= '<p style="margin:0 0 16px">' . $p . '</p>';
    }

    $tel  = trim((string)($cc['phone'] ?? ''));
    $mail = trim((string)($cc['email'] ?? ''));
    $contact = array_filter([
        $tel !== ''  ? 'Tel: ' . $h($tel) : '',
        $mail !== '' ? '<a href="mailto:' . $h($mail) . '" style="color:#7b1d30;text-decoration:none">' . $h($mail) . '</a>' : '',
        $web !== ''  ? $h($web) : '',
    ]);
    $brand = $logo !== ''
        ? '<img src="' . $h($logo) . '" alt="' . $h($co) . '" height="44" style="display:block;height:44px;max-width:220px;border:0">'
        : '<span style="font-size:22px;font-weight:bold;letter-spacing:3px;color:#ffffff;text-transform:uppercase">' . $h($co) . '</span>';
    $why = 'You are receiving this because you enquired with ' . $h($co) . '.';
    $out = $unsubUrl !== ''
        ? ' <a href="' . $h($unsubUrl) . '" style="color:#7b1d30">Stop these e-mails</a>.'
        : ' Reply with STOP and we will not write again.';

    return '<!DOCTYPE html><html><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . $h($subject) . '</title></head>'
         . '<body style="margin:0;padding:0;background:#f4eff1;font-family:Arial,Helvetica,sans-serif;color:#1f1418">'
         . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#f4eff1"><tr><td align="center" style="padding:28px 12px">'
         . '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px;background:#ffffff;border-radius:14px;overflow:hidden">'
         . '<tr><td style="background:#7b1d30;padding:24px 30px">' . $brand . '</td></tr>'
         . '<tr><td style="height:4px;line-height:4px;font-size:0;background:#c8963e">&nbsp;</td></tr>'
         . '<tr><td style="padding:32px 30px 8px;font-size:15px;line-height:1.65;color:#1f1418">' . $paras
         . '<p style="margin:22px 0 0">Kind regards,<br><b>Karl</b><br><span style="color:#8a7d83;font-size:13px">Customer Care · ' . $h($co) . '</span></p></td></tr>'
         . ($contact ? '<tr><td style="padding:18px 30px 26px;font-size:13px;color:#5e4a52;border-top:1px solid #f1e8eb">' . implode(' &nbsp;·&nbsp; ', $contact) . '</td></tr>' : '')
         . '<tr><td style="background:#faf6f7;padding:16px 30px;font-size:11.5px;line-height:1.6;color:#8a7d83">' . $why . $out
         . ($addr !== '' ? '<br>' . $h($addr) : '') . '</td></tr>'
         . '</table></td></tr></table></body></html>';
}

/* ── Who is due ───────────────────────────────────────────────────────────── */

/** A lead can be reached on something. */
function amHasContactSql(): string
{
    return "((l.phone IS NOT NULL AND l.phone <> '') OR (l.email IS NOT NULL AND l.email <> ''))";
}

/**
 * The leads with a message due now, the welcomes first (they are the ones that
 * go stale), then the check-ins longest overdue first. Ignores the sending
 * hours, the daily cap and the live-conversation hold; amRun() applies those.
 */
function amDue(PDO $db, array $S, int $limit = 50): array
{
    amSchema($db);
    $limit = max(1, min(1000, $limit));
    $c     = amHasContactSql();
    $out   = [];
    if ($S['welcome'] && $S['since'] !== '') {
        try {
            $st = $db->prepare("SELECT l.id, l.name, l.phone, l.email, l.stage, l.assigned_to, l.created_at, u.name AS agent_name,
                                       'welcome' AS kind, 1 AS seq, DATE_ADD(l.created_at, INTERVAL 1 DAY) AS due_at
                                  FROM crm_leads l LEFT JOIN users u ON u.id = l.assigned_to
                                 WHERE l.stage <> 'lost' AND COALESCE(l.auto_msg_optout, 0) = 0 AND l.import_batch IS NULL AND $c
                                   AND l.created_at <= DATE_SUB(NOW(), INTERVAL 1 DAY)
                                   AND l.created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
                                   AND l.created_at >= DATE_SUB(?, INTERVAL 1 DAY)
                                   AND NOT EXISTS (SELECT 1 FROM crm_auto_messages m WHERE m.lead_id = l.id AND m.kind = 'welcome'
                                                    AND (m.status <> 'failed' OR m.attempts >= " . AM_ATTEMPTS . " OR m.updated_at > DATE_SUB(NOW(), INTERVAL 20 HOUR)))
                              ORDER BY l.created_at ASC, l.id ASC LIMIT $limit");
            $st->execute([$S['since']]);
            $out = $st->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) { error_log('amDue welcome: ' . $e->getMessage()); }
    }
    if ($S['checkin']) {
        $in = "'" . implode("','", array_keys(AM_STAGES)) . "'";
        try {
            // A check-in counts once it went, was skipped, or was given up on; a
            // failure still being retried keeps its number and its turn.
            $st = $db->prepare("SELECT l.id, l.name, l.phone, l.email, l.stage, l.assigned_to, l.created_at, u.name AS agent_name,
                                       'checkin' AS kind, COALESCE(x.n, 0) + 1 AS seq,
                                       DATE_ADD(GREATEST(l.created_at, COALESCE(x.last_at, l.created_at)), INTERVAL ? DAY) AS due_at
                                  FROM crm_leads l
                                  LEFT JOIN users u ON u.id = l.assigned_to
                                  LEFT JOIN (SELECT lead_id, MAX(seq) AS n, MAX(COALESCE(done_at, created_at)) AS last_at
                                               FROM crm_auto_messages
                                              WHERE kind = 'checkin' AND (status <> 'failed' OR attempts >= " . AM_ATTEMPTS . ")
                                           GROUP BY lead_id) x ON x.lead_id = l.id
                                 WHERE l.stage IN ($in) AND COALESCE(l.auto_msg_optout, 0) = 0 AND $c
                                   AND GREATEST(l.created_at, COALESCE(x.last_at, l.created_at)) <= DATE_SUB(NOW(), INTERVAL ? DAY)
                                   AND NOT EXISTS (SELECT 1 FROM crm_auto_messages f WHERE f.lead_id = l.id AND f.kind = 'checkin'
                                                    AND f.status = 'failed' AND f.attempts < " . AM_ATTEMPTS . " AND f.updated_at > DATE_SUB(NOW(), INTERVAL 20 HOUR))
                                   AND NOT EXISTS (SELECT 1 FROM crm_auto_messages s WHERE s.lead_id = l.id AND s.status IN ('sent','sending')
                                                    AND s.created_at > DATE_SUB(NOW(), INTERVAL 3 DAY))
                              ORDER BY due_at ASC, l.id ASC LIMIT $limit");
            $st->execute([$S['days'], $S['days']]);
            $out = array_merge($out, $st->fetchAll(PDO::FETCH_ASSOC));
        } catch (\Throwable $e) { error_log('amDue checkin: ' . $e->getMessage()); }
    }
    return $out;
}

/* ── Sending ──────────────────────────────────────────────────────────────── */

/**
 * Takes a message for sending: the row is written before anything goes out, so
 * two runs at once cannot both send it. A failure can be taken again once a day
 * has passed, up to AM_ATTEMPTS tries. 0 when someone else has it.
 */
function amClaim(PDO $db, int $leadId, string $kind, int $seq): int
{
    try {
        $db->prepare("INSERT INTO crm_auto_messages (lead_id, kind, seq, status, attempts, created_at, updated_at)
                      VALUES (?, ?, ?, 'sending', 1, NOW(), NOW())")->execute([$leadId, $kind, $seq]);
        return (int)$db->lastInsertId();
    } catch (\Throwable $e) {
        try {
            $st = $db->prepare("UPDATE crm_auto_messages SET status = 'sending', attempts = attempts + 1, error = NULL, updated_at = NOW()
                                 WHERE lead_id = ? AND kind = ? AND seq = ? AND status = 'failed' AND attempts < " . AM_ATTEMPTS . "
                                   AND updated_at <= DATE_SUB(NOW(), INTERVAL 20 HOUR)");
            $st->execute([$leadId, $kind, $seq]);
            if ($st->rowCount() !== 1) return 0;
            $id = $db->prepare("SELECT id FROM crm_auto_messages WHERE lead_id = ? AND kind = ? AND seq = ?");
            $id->execute([$leadId, $kind, $seq]);
            return (int)$id->fetchColumn();
        } catch (\Throwable $e2) {
            error_log('amClaim: ' . $e2->getMessage());
            return 0;
        }
    }
}

function amSettle(PDO $db, int $rowId, string $status, string $wa, string $email, string $error = '', ?int $waMessageId = null): void
{
    try {
        $db->prepare("UPDATE crm_auto_messages SET status = ?, whatsapp = ?, email = ?, error = ?, wa_message_id = ?, updated_at = NOW(), done_at = NOW()
                       WHERE id = ?")
           ->execute([$status, $wa, $email, $error !== '' ? mb_substr($error, 0, 250) : null, $waMessageId ?: null, $rowId]);
    } catch (\Throwable $e) { error_log('amSettle: ' . $e->getMessage()); }
}

/** A note on the lead's timeline, in Karl's name rather than anybody's. */
function amNote(PDO $db, int $leadId, string $text): void
{
    try {
        $db->prepare("INSERT INTO crm_activities (lead_id, type, summary, created_by) VALUES (?, 'note', ?, NULL)")->execute([$leadId, $text]);
    } catch (\Throwable $e) { error_log('amNote: ' . $e->getMessage()); }
}

/**
 * The customer's WhatsApp thread: whether they asked us to stop, and whether a
 * conversation is going on right now.
 */
function amThread(PDO $db, string $chatId): array
{
    $out = ['id' => 0, 'stop' => false, 'live' => false];
    try {
        $st = $db->prepare("SELECT id FROM wa_conversations WHERE chat_id = ? LIMIT 1");
        $st->execute([$chatId]);
        $out['id'] = (int)$st->fetchColumn();
        if (!$out['id']) return $out;
        $st = $db->prepare("SELECT
                                EXISTS(SELECT 1 FROM wa_messages WHERE conversation_id = ? AND direction = 'in'
                                        AND LOWER(TRIM(body)) REGEXP '^(stop|unsubscribe|opt[ -]?out|remove me)([^a-z]|$)') AS s,
                                EXISTS(SELECT 1 FROM wa_messages WHERE conversation_id = ? AND sent_at > DATE_SUB(NOW(), INTERVAL 2 DAY)) AS l");
        $st->execute([$out['id'], $out['id']]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $out['stop'] = !empty($r['s']);
        $out['live'] = !empty($r['l']);
    } catch (\Throwable $e) { /* no WhatsApp tables yet: nothing said either way */ }
    return $out;
}

/** Stops (or restarts) the automatic messages to a lead. */
function amOptOut(PDO $db, int $leadId, bool $out, string $by): void
{
    amSchema($db);
    try {
        $db->prepare("UPDATE crm_leads SET auto_msg_optout = ?, auto_msg_optout_at = " . ($out ? 'NOW()' : 'NULL') . ", auto_msg_optout_by = ? WHERE id = ?")
           ->execute([$out ? 1 : 0, $out ? mb_substr($by, 0, 60) : null, $leadId]);
    } catch (\Throwable $e) { error_log('amOptOut: ' . $e->getMessage()); return; }
    $why = match (true) {
        !$out                   => 'Automatic messages from Karl started again by ' . $by . '.',
        $by === 'whatsapp'      => 'Automatic messages from Karl stopped: the customer replied STOP on WhatsApp.',
        $by === 'email'         => 'Automatic messages from Karl stopped: the customer unsubscribed from the e-mails.',
        default                 => 'Automatic messages from Karl stopped by ' . $by . '.',
    };
    amNote($db, $leadId, $why);
}

/**
 * Sends one lead its message, on every channel it can be reached on.
 * result: sent | failed | skipped | held | opted out | taken | would send
 */
function amSendOne(PDO $db, array $S, array $ch, array $lead, bool $dry = false): array
{
    $leadId = (int)$lead['id'];
    $kind   = (string)$lead['kind'];
    $seq    = (int)$lead['seq'];
    $phone  = trim((string)($lead['phone'] ?? ''));
    $email  = trim((string)($lead['email'] ?? ''));
    $r = ['lead' => $leadId, 'name' => (string)$lead['name'], 'kind' => $kind, 'whatsapp' => 'none', 'email' => 'none', 'result' => '', 'error' => ''];

    $chatId = $ch['wa'] && $phone !== '' ? waChatId($phone) : null;
    $thread = ['id' => 0, 'stop' => false, 'live' => false];
    if ($chatId !== null) {
        $thread = amThread($db, $chatId);
        if ($thread['stop']) {
            if (!$dry) amOptOut($db, $leadId, true, 'whatsapp');
            $r['result'] = 'opted out';
            return $r;
        }
        // Mid-conversation: tomorrow will do.
        if ($thread['live']) { $r['result'] = 'held'; return $r; }
    }
    $mailOk = $ch['email'] && $email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL);

    if ($chatId === null && !$mailOk) {
        // Nothing to reach them on. Written down so they are not looked at again
        // every few minutes; a check-in comes round again in two weeks.
        if (!$dry && ($id = amClaim($db, $leadId, $kind, $seq))) amSettle($db, $id, 'skipped', 'none', 'none', 'No WhatsApp number or e-mail address that can be used.');
        $r['result'] = 'skipped';
        return $r;
    }
    if ($dry) {
        $r['whatsapp'] = $chatId !== null ? 'would send' : 'none';
        $r['email']    = $mailOk ? 'would send' : 'none';
        $r['result']   = 'would send';
        return $r;
    }
    $rowId = amClaim($db, $leadId, $kind, $seq);
    if (!$rowId) { $r['result'] = 'taken'; return $r; }

    $errors = []; $waMsg = null;
    if ($chatId !== null) {
        $w = sendWhatsApp($phone, amWhatsAppText($S, $kind, $lead), 'lead_auto_' . $kind, $leadId);
        $r['whatsapp'] = $w['ok'] ? 'sent' : 'failed';
        if (!$w['ok']) $errors[] = 'WhatsApp: ' . ($w['error'] ?: 'not sent');
        $waMsg = (int)($w['message_id'] ?? 0) ?: null;
    }
    if ($mailOk) {
        $subject = amFill($S[$kind . '_subject'], $lead);
        $m = sendMail($email, (string)$lead['name'], $subject,
                      amEmailHtml($subject, amFill($S[$kind . '_text'], $lead), amUnsubscribeUrl($db, $leadId)),
                      'lead_auto_' . $kind, $leadId);
        $r['email'] = !empty($m['ok']) ? 'sent' : 'failed';
        if (empty($m['ok'])) $errors[] = 'E-mail: ' . ((string)($m['error'] ?? '') ?: 'not sent');
    }
    $ok = $r['whatsapp'] === 'sent' || $r['email'] === 'sent';
    $r['result'] = $ok ? 'sent' : 'failed';
    $r['error']  = implode(' · ', $errors);
    amSettle($db, $rowId, $r['result'], $r['whatsapp'], $r['email'], $r['error'], $waMsg);

    if ($ok) {
        $how = implode(' and ', array_keys(array_filter(['WhatsApp' => $r['whatsapp'] === 'sent', 'e-mail' => $r['email'] === 'sent'])));
        amNote($db, $leadId, $kind === 'welcome'
            ? 'Karl sent the welcome message automatically, by ' . $how . '.'
            : 'Karl sent the ' . $S['days'] . '-day check-in automatically, by ' . $how . '.');
        // The thread on the lead, so the conversation shows on their page.
        if ($chatId !== null) {
            try {
                $db->prepare("UPDATE wa_conversations SET lead_id = COALESCE(lead_id, ?) WHERE chat_id = ?")->execute([$leadId, $chatId]);
            } catch (\Throwable $_) {}
        }
    }
    return $r;
}

/** Messages that went out (or are going) today: what the daily cap counts. */
function amSentToday(PDO $db): int
{
    try {
        return (int)$db->query("SELECT COUNT(*) FROM crm_auto_messages
                                 WHERE status = 'sending' OR (status IN ('sent','failed') AND done_at >= CURDATE())")->fetchColumn();
    } catch (\Throwable $e) { return 0; }
}

/**
 * One pass: a few messages, inside the hours, under the cap. $max is how many
 * to attempt this pass (default 6); $dry says who would get what and sends
 * nothing.
 */
function amRun(PDO $db, bool $dry = false, ?int $max = null, bool $anyHour = false): array
{
    amSchema($db);
    $S   = amSettings();
    $out = ['ran' => false, 'reason' => '', 'dry' => $dry, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'held' => 0, 'optedOut' => 0, 'rows' => []];
    if (!$S['enabled'] && !$dry) { $out['reason'] = 'Switched off.'; return $out; }
    $ch = amChannels($S);
    if (!$ch['wa'] && !$ch['email']) { $out['reason'] = 'Neither WhatsApp nor e-mail is connected.'; return $out; }
    $clock = amClock($db);
    if (!$anyHour && !amInHours($S, $clock)) { $out['reason'] = 'Outside the sending hours.'; return $out; }

    $lock = false;
    if (!$dry) {
        try { $lock = (int)$db->query("SELECT GET_LOCK('mascardi_crm_auto_messages', 0)")->fetchColumn() === 1; } catch (\Throwable $_) { $lock = true; }
        if (!$lock) { $out['reason'] = 'Another pass is running.'; return $out; }
    }
    try {
        $left = $dry ? PHP_INT_MAX : $S['cap'] - amSentToday($db);
        if ($left <= 0) { $out['reason'] = 'Today\'s limit of ' . $S['cap'] . ' has been reached.'; return $out; }
        $batch = (int)min($left, max(1, $max ?? 6));
        $tried = 0; $waFails = 0; $lastWa = false;
        foreach (amDue($db, $S, $batch * 4) as $lead) {
            if ($tried >= $batch) break;
            // The WhatsApp Web bridge is a phone: a burst of identical messages to
            // people who have not saved the number is how numbers get banned.
            if ($lastWa && !$dry && waProvider() === 'green') sleep(random_int(5, 12));
            $r = amSendOne($db, $S, $ch, $lead, $dry);
            $out['rows'][] = $r;
            $lastWa = in_array($r['whatsapp'], ['sent', 'failed'], true);
            switch ($r['result']) {
                case 'sent': case 'would send': $out['sent']++;   $tried++; break;
                case 'failed':                  $out['failed']++; $tried++; break;
                case 'skipped':                 $out['skipped']++; break;
                case 'held':                    $out['held']++; break;
                case 'opted out':               $out['optedOut']++; break;
            }
            // WhatsApp failing three times running is the connection, not the
            // customers: stop, and let the next pass try again.
            if ($r['whatsapp'] === 'failed') {
                if (++$waFails >= 3) { $out['reason'] = 'WhatsApp failed three times running; stopped until the next pass.'; break; }
            } elseif ($r['whatsapp'] === 'sent') {
                $waFails = 0;
            }
        }
        $out['ran'] = true;
    } finally {
        if ($lock) { try { $db->query("SELECT RELEASE_LOCK('mascardi_crm_auto_messages')"); } catch (\Throwable $_) {} }
    }
    if (!$dry) amPut($db, 'crm_auto_last_run', $clock['now']);
    return $out;
}

/** From the browsers: a pass at most every eight minutes, however many ask. */
function amTick(PDO $db): array
{
    if ((string)getSetting('crm_auto_enabled', '0') !== '1') return ['ran' => false, 'reason' => 'Switched off.'];
    $clock = amClock($db);
    $last  = amGet($db, 'crm_auto_last_tick');
    if ($last !== '' && strtotime($last) > strtotime($clock['now']) - 480) return ['ran' => false, 'reason' => 'Ran a moment ago.'];
    amPut($db, 'crm_auto_last_tick', $clock['now']);
    return amRun($db);
}

/* ── For the pages ────────────────────────────────────────────────────────── */

/** The figures at the top of the Automatic Messages page. */
function amStats(PDO $db, array $S): array
{
    amSchema($db);
    $one = static function (string $sql) use ($db): int {
        try { return (int)$db->query($sql)->fetchColumn(); } catch (\Throwable $e) { return 0; }
    };
    $in = "'" . implode("','", array_keys(AM_STAGES)) . "'";
    return [
        'today'     => $one("SELECT COUNT(*) FROM crm_auto_messages WHERE status = 'sent' AND done_at >= CURDATE()"),
        'week'      => $one("SELECT COUNT(*) FROM crm_auto_messages WHERE status = 'sent' AND done_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)"),
        'welcomes'  => $one("SELECT COUNT(*) FROM crm_auto_messages WHERE kind = 'welcome' AND status = 'sent' AND done_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)"),
        'checkins'  => $one("SELECT COUNT(*) FROM crm_auto_messages WHERE kind = 'checkin' AND status = 'sent' AND done_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)"),
        'failed'    => $one("SELECT COUNT(*) FROM crm_auto_messages WHERE status = 'failed' AND updated_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)"),
        'optedOut'  => $one("SELECT COUNT(*) FROM crm_leads WHERE auto_msg_optout = 1"),
        'inCadence' => $one("SELECT COUNT(*) FROM crm_leads l WHERE l.stage IN ($in) AND COALESCE(l.auto_msg_optout, 0) = 0 AND " . amHasContactSql()),
        'due'       => count(amDue($db, $S, 1000)),
    ];
}

/** The latest messages, newest first. */
function amLog(PDO $db, int $limit = 60, string $only = ''): array
{
    amSchema($db);
    try {
        $where = $only === 'failed' ? "WHERE m.status = 'failed'" : '';
        return $db->query("SELECT m.*, l.name AS lead_name, l.stage, l.phone, l.email
                             FROM crm_auto_messages m LEFT JOIN crm_leads l ON l.id = m.lead_id
                             $where ORDER BY COALESCE(m.done_at, m.updated_at) DESC, m.id DESC LIMIT " . max(1, min(500, $limit)))
                  ->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) { return []; }
}

/** One lead's standing, for the card on their page. */
function amLeadStatus(PDO $db, array $lead): array
{
    amSchema($db);
    $S    = amSettings();
    $rows = [];
    try {
        $st = $db->prepare("SELECT * FROM crm_auto_messages WHERE lead_id = ? ORDER BY id DESC");
        $st->execute([(int)$lead['id']]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $_) {}
    $opt = [];
    try {
        $st = $db->prepare("SELECT auto_msg_optout, auto_msg_optout_at, auto_msg_optout_by FROM crm_leads WHERE id = ?");
        $st->execute([(int)$lead['id']]);
        $opt = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    } catch (\Throwable $_) {}

    $welcome = null; $last = null; $sent = 0; $anchor = (string)$lead['created_at'];
    foreach ($rows as $m) {
        if ($m['kind'] === 'welcome' && $welcome === null) $welcome = $m;
        if ($m['kind'] !== 'checkin') continue;
        if ($m['status'] === 'sent') { $sent++; if ($last === null) $last = $m; }
        $counts = $m['status'] !== 'failed' || (int)$m['attempts'] >= AM_ATTEMPTS;
        $at = (string)($m['done_at'] ?: $m['created_at']);
        if ($counts && $at > $anchor) $anchor = $at;
    }
    $inCadence = array_key_exists((string)$lead['stage'], AM_STAGES);
    return [
        'settings' => $S,
        'optedOut' => !empty($opt['auto_msg_optout']),
        'optedAt'  => $opt['auto_msg_optout_at'] ?? null,
        'optedBy'  => (string)($opt['auto_msg_optout_by'] ?? ''),
        'welcome'  => $welcome,
        'lastCheckin' => $last,
        'checkins' => $sent,
        'inCadence'=> $inCadence,
        'next'     => $inCadence ? date('Y-m-d H:i:s', strtotime($anchor . ' +' . $S['days'] . ' days')) : null,
        'reachable'=> trim((string)($lead['phone'] ?? '')) !== '' || trim((string)($lead['email'] ?? '')) !== '',
    ];
}

/** Sends both messages to an address of the manager's choosing, touching no lead. */
function amSendTest(array $S, string $phone, string $email, string $name): array
{
    $lead = ['id' => 0, 'name' => $name !== '' ? $name : 'Test Customer', 'agent_name' => (string)(authUser()['name'] ?? '')];
    $out  = [];
    foreach (['welcome', 'checkin'] as $kind) {
        if ($phone !== '') {
            $w = sendWhatsApp($phone, amWhatsAppText($S, $kind, $lead), 'lead_auto_test', 0);
            $out[] = ($kind === 'welcome' ? 'Welcome' : 'Check-in') . ' on WhatsApp: ' . ($w['ok'] ? 'sent' : 'failed (' . $w['error'] . ')');
        }
        if ($email !== '') {
            $subject = amFill($S[$kind . '_subject'], $lead);
            $m = sendMail($email, $lead['name'], $subject, amEmailHtml($subject, amFill($S[$kind . '_text'], $lead), ''), 'lead_auto_test', 0);
            $out[] = ($kind === 'welcome' ? 'Welcome' : 'Check-in') . ' by e-mail: ' . (!empty($m['ok']) ? 'sent' : 'failed (' . ($m['error'] ?? '') . ')');
        }
    }
    return $out;
}

} // function_exists('amSettings')
