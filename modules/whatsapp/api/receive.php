<?php
/**
 * The webhook — where customers' messages arrive.
 *
 * This is the only file in the module that answers without a login, because the
 * provider is not a person and has no session. That makes it the one piece worth
 * being careful about:
 *
 *   · A secret in the address proves the caller is the provider. Without it
 *     anyone who guessed this URL could write messages into the inbox that look
 *     like they came from a customer, which is a more interesting attack than it
 *     first sounds — invent a message from a buyer agreeing a price.
 *   · It answers 200 quickly and does the work after. Providers retry anything
 *     slow, and a retry that arrives while the first is still writing is how the
 *     same sentence lands in a thread twice.
 *   · It never echoes anything back. An error page here would be a free oracle
 *     telling an attacker whether they had guessed the secret.
 */

require_once __DIR__ . '/../../../includes/functions.php';
require_once __DIR__ . '/../_wa.php';
require_once __DIR__ . '/../_auto.php';

// No session, no cookies, nothing to leak.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/** Answer and hang up, so the provider stops waiting; then keep working. */
function waAck(): void
{
    echo '{"ok":true}';
    if (function_exists('fastcgi_finish_request')) { fastcgi_finish_request(); return; }
    // Without FPM the best available is to flush and let the rest run.
    if (ob_get_level() > 0) @ob_end_flush();
    @flush();
}

$secret = trim((string)getSetting('wa_webhook_secret', ''));

/**
 * Meta's verification handshake.
 *
 * The official API will not deliver anything until it has called this
 * address once with a challenge and had the challenge echoed back as plain
 * text. It is answered above the ?k= gate below, for two reasons: the verify
 * token is the only credential this particular request carries, and doing it
 * here means the callback verifies whether or not somebody remembered to
 * leave the secret on the end of the address they pasted into Meta.
 *
 * PHP rewrites the dots in hub.mode to underscores, so both spellings are
 * read rather than trusting which one arrives.
 *
 * The other provider never sends these parameters, so nothing about the
 * existing connection changes.
 */
$hubMode      = (string)($_GET['hub_mode']         ?? $_GET['hub.mode']         ?? '');
$hubToken     = (string)($_GET['hub_verify_token'] ?? $_GET['hub.verify_token'] ?? '');
$hubChallenge = (string)($_GET['hub_challenge']    ?? $_GET['hub.challenge']    ?? '');

if ($hubMode !== '' || $hubChallenge !== '') {
    if ($secret !== '' && $hubMode === 'subscribe' && hash_equals($secret, $hubToken)) {
        // The raw challenge and nothing else. Meta compares the body byte for
        // byte, so a JSON wrapper or a stray newline fails the check.
        header('Content-Type: text/plain; charset=utf-8');
        echo $hubChallenge;
        // Recorded so the setup page can say the callback is verified instead
        // of leaving somebody to wonder whether it took.
        try {
            getDB()->prepare("INSERT INTO settings (setting_key, setting_value)
                              VALUES ('wa_cloud_verified_at', ?)
                              ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
                   ->execute([date('Y-m-d H:i:s')]);
        } catch (\Throwable $_) {}
        exit;
    }
    // 403 rather than the 404 used below. This path is reached only by a
    // request already announcing itself as Meta's, so there is nothing to
    // conceal, and the dashboard shows the reason -- which is the difference
    // between fixing a mistyped token and guessing at a silent failure.
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'verify token mismatch';
    exit;
}

$given = (string)($_GET['k'] ?? '');
if ($given === '') {
    $auth = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    if (stripos($auth, 'bearer ') === 0) $given = trim(substr($auth, 7));
}

// A configured secret is required. hash_equals so a wrong guess takes the same
// time as any other wrong guess.
if ($secret === '' || !hash_equals($secret, $given)) {
    http_response_code(404);          // 404, not 403: do not confirm this exists
    echo '{"ok":false}';
    error_log('wa receive: rejected a call with a bad or missing secret from '
              . ($_SERVER['REMOTE_ADDR'] ?? '?'));
    exit;
}

$raw = file_get_contents('php://input') ?: '';
waAck();

if ($raw === '') exit;
$payload = json_decode($raw, true);
if (!is_array($payload)) {
    error_log('wa receive: payload was not JSON');
    exit;
}

/**
 * Write down that the provider called, and what about.
 *
 * This is the only unarguable fact on the setup page. Everything else there is
 * a reading of somebody's settings, and settings can be right while delivery
 * is broken; a timestamp written by this file means the provider reached us.
 *
 * The kind matters as much as the time. The official API is subscribed to
 * webhook fields one at a time, and an account subscribed to delivery receipts
 * but not to `messages` calls this endpoint all day long without ever
 * delivering a customer's words -- a fault that is invisible if all that is
 * recorded is "something arrived".
 *
 * Throttled to a minute. A busy day is thousands of delivery receipts, and the
 * page cannot tell 10:31:02 from 10:31:48.
 */
$waTouchCallback = function (array $payload): void {
    try {
        $kind = 'other';
        // Meta: entry[].changes[].value carries one or the other.
        $val = $payload['entry'][0]['changes'][0]['value'] ?? null;
        if (is_array($val)) {
            if (!empty($val['messages']))      $kind = 'message';
            elseif (!empty($val['statuses']))  $kind = 'receipt';
        } elseif (isset($payload['typeWebhook'])) {
            $t = (string)$payload['typeWebhook'];
            if (str_contains($t, 'incomingMessage'))      $kind = 'message';
            elseif (str_contains($t, 'MessageStatus'))    $kind = 'receipt';
        }

        $db   = getDB();
        $prev = trim((string)getSetting('wa_last_callback_at', ''));
        $prevKind = trim((string)getSetting('wa_last_callback_kind', ''));
        // A real message always gets written, even inside the throttle window:
        // it is the one the page most wants to be able to report.
        if ($kind !== 'message' && $prev !== '' && strtotime($prev) > time() - 60) return;

        $st = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?,?)
                            ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $st->execute(['wa_last_callback_at', date('Y-m-d H:i:s')]);
        // "other" never overwrites a known kind: a stray payload should not
        // erase the knowledge that messages were arriving an hour ago.
        if ($kind !== 'other' || $prevKind === '') {
            $st->execute(['wa_last_callback_kind', $kind]);
        }
    } catch (\Throwable $e) {
        error_log('wa receive callback mark: ' . $e->getMessage());
    }
};
$waTouchCallback($payload);

/**
 * What the official API tells us about the account itself.
 *
 *   · entry[].id is the WhatsApp Business Account id, from Meta's own hand.
 *     It is written down so the connection page can correct a mistyped one
 *     (the phone number id sits beside it on Meta's page and is easily
 *     copied instead), which otherwise breaks the receiving check.
 *   · When a customer's message for this number arrives, the time is written
 *     down: the receiving panel's proof that Meta is delivering here, kept
 *     apart from the other provider's calls.
 *   · phone_number_name_update is Meta's decision on the display name. Until
 *     a name is approved Meta refuses every message (error 131037), and the
 *     decision arrives at a moment nobody is watching, so it is kept for the
 *     connection page and the administrators are told at once.
 *
 * Times come from the database clock, which runs on Nairobi time.
 */
$waLearnFromMeta = function (array $payload): void {
    if (($payload['object'] ?? '') !== 'whatsapp_business_account') return;
    try {
        $db      = getDB();
        $phoneId = trim((string)getSetting('wa_cloud_phone_id', ''));
        $put     = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?,?)
                                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $now     = (string)$db->query("SELECT NOW()")->fetchColumn();

        foreach ((array)($payload['entry'] ?? []) as $entry) {
            $waba = preg_replace('/\D+/', '', (string)($entry['id'] ?? '')) ?? '';
            foreach ((array)($entry['changes'] ?? []) as $change) {
                $field = (string)($change['field'] ?? '');
                $val   = (array)($change['value'] ?? []);
                $pid   = (string)($val['metadata']['phone_number_id'] ?? '');

                if ($pid !== '' && $pid === $phoneId) {
                    if ($waba !== '' && $waba !== trim((string)getSetting('wa_cloud_waba_seen', ''))) {
                        $put->execute(['wa_cloud_waba_seen', $waba]);
                    }
                    if ($field === 'messages' && !empty($val['messages'])) {
                        $put->execute(['wa_cloud_msg_at', $now]);
                    }
                }

                if ($field === 'phone_number_name_update') {
                    $decision = strtoupper(trim((string)($val['decision'] ?? '')));
                    $name     = trim((string)($val['requested_verified_name'] ?? ''));
                    $reason   = trim((string)($val['rejection_reason'] ?? ''));
                    $put->execute(['wa_cloud_name_update', json_encode([
                        'decision' => $decision,
                        'name'     => $name,
                        'reason'   => $reason,
                        'number'   => (string)($val['display_phone_number'] ?? ''),
                        'at'       => $now,
                    ], JSON_UNESCAPED_UNICODE)]);

                    require_once __DIR__ . '/../../../includes/notifications.php';
                    $link = BASE_URL . '/modules/whatsapp/connect.php#sending';
                    if ($decision === 'APPROVED') {
                        notifyRoles(['super_admin', 'admin'], 'alert',
                            'WhatsApp display name approved',
                            'Meta approved "' . $name . '". Open WhatsApp → Connection and press '
                            . 'Re-register to start sending.', $link);
                    } elseif ($decision === 'REJECTED') {
                        notifyRoles(['super_admin', 'admin'], 'alert',
                            'WhatsApp display name rejected',
                            'Meta rejected "' . $name . '"' . ($reason !== '' ? ' (' . $reason . ')' : '')
                            . '. Submit a different name from WhatsApp → Connection.', $link);
                    }
                    logActivity('update', 'settings', 0,
                        'WhatsApp display name "' . $name . '": Meta decision ' . ($decision ?: 'unknown')
                        . ($reason !== '' ? ' (' . $reason . ')' : '') . '.');
                }
            }
        }
    } catch (\Throwable $e) {
        error_log('wa receive meta account: ' . $e->getMessage());
    }
};
$waLearnFromMeta($payload);

try {
    $db = getDB();
    waMigrate($db);

    $msg = waDriverInbound($payload);
    // null is the ordinary case, not a failure: delivery receipts, typing
    // indicators and group traffic all land here and none of them are messages.
    if ($msg === null) exit;

    $rowId = waRecordInbound($db, $msg);
    if ($rowId <= 0) exit;   // already filed, or could not be filed

    // Tell whoever is meant to be answering. The thread carries an agent once it
    // has been matched to a lead, so the notification goes to a person rather
    // than to a room.
    $conv = waConversation($db, (string)$msg['chat_id']);
    if ($conv) {
        $who  = trim((string)($conv['contact_name'] ?? '')) ?: (string)($conv['contact_phone'] ?? 'A customer');
        $body = trim((string)$msg['body']);
        if ($body === '') $body = ucfirst((string)$msg['type']) . ' received';

        require_once __DIR__ . '/../../../includes/notifications.php';
        $link = BASE_URL . '/modules/whatsapp/index.php?id=' . (int)$conv['id'];

        if (!empty($conv['assigned_to'])) {
            createNotification((int)$conv['assigned_to'], 'chat',
                'WhatsApp from ' . $who, mb_substr($body, 0, 140), $link);
        } else {
            notifyRoles(['customer_relations', 'sales_manager', 'sales_officer', 'admin'],
                'chat', 'WhatsApp from ' . $who, mb_substr($body, 0, 140), $link);
        }

        // Should Karl say something? Almost always the answer is no, because
        // during working hours a colleague gets first refusal and the grace
        // period has only just started. Out of hours it answers at once:
        // nobody is coming, and a customer who writes at ten at night is
        // better served by "we have you, we open at eight" than by silence
        // until morning. The in-hours case is picked up by cron_auto.php,
        // because a grace period expiring is not an event anything sends.
        try {
            if (waAutoEnabled()) waAutoRespond($db, (int)$conv['id']);
        } catch (\Throwable $e) {
            // The customer's message is already filed and the team already
            // told. A failure to add a courtesy reply must not undo either.
            error_log('wa auto-reply: ' . $e->getMessage());
        }
    }
} catch (\Throwable $e) {
    // The provider has already been told 200, so there is nobody left to tell.
    error_log('wa receive: ' . $e->getMessage());
}
