<?php
/**
 * WhatsApp — the connection, set up once by an administrator.
 *
 * The whole point of this page is that it is used rarely and by one person. An
 * admin links the company phone here, and from that moment every member of
 * staff with WhatsApp rights sends and receives through the same number, from
 * their own login, with the whole thread kept against the customer's record.
 *
 * It is also where the connection is diagnosed when something stops, so it
 * states plainly what is wrong and what to do rather than showing a red dot.
 */

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_wa.php';
require_once __DIR__ . '/_auto.php';
requireLogin();

if (!waCanAdmin()) {
    setFlash('error', 'Setting up WhatsApp is an administrator job.');
    redirect(BASE_URL . '/modules/whatsapp/index.php');
}

$db = getDB();
waMigrate($db);
$me = authUser();

/**
 * The webhook address carries its own secret.
 *
 * Generated once, on first view, so the endpoint is never briefly open: an
 * unauthenticated URL that writes into the inbox would let anyone who found it
 * invent a message from a customer. Regenerating it here would silently break
 * a working connection, so it is made once and kept.
 */
$hookSecret = trim((string)getSetting('wa_webhook_secret', ''));
if ($hookSecret === '') {
    $hookSecret = bin2hex(random_bytes(24));
    try {
        $db->prepare("INSERT INTO settings (setting_key, setting_value)
                      VALUES ('wa_webhook_secret', ?)
                      ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
           ->execute([$hookSecret]);
    } catch (\Throwable $e) { error_log('wa webhook secret: ' . $e->getMessage()); }
}
// Two forms of the same thing. The plain one is what the provider is given,
// with the secret travelling as its webhook token in an Authorization header;
// the one carrying ?k= is kept for providers that cannot send a header.
$plainHook  = rtrim(BASE_URL, '/') . '/modules/whatsapp/api/receive.php';
$webhookUrl = $plainHook . '?k=' . $hookSecret;

// Written by the webhook itself the moment Meta's challenge is answered, so
// the panel below can state plainly whether the callback took rather than
// leaving somebody to read it off the dashboard in another tab.
$cloudVerifiedAt = trim((string)getSetting('wa_cloud_verified_at', ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';
    $back   = BASE_URL . '/modules/whatsapp/connect.php';

    if ($action === 'save') {
        $provider = ($_POST['provider'] ?? 'green') === 'cloud' ? 'cloud' : 'green';
        $vals = ['wa_provider' => $provider];

        if ($provider === 'green') {
            $vals['wa_green_instance'] = trim($_POST['green_instance'] ?? '');
            $vals['wa_green_host']     = rtrim(trim($_POST['green_host'] ?? '') ?: 'https://api.greenapi.com', '/');
            // A blank token means "leave it alone" — the form never shows the
            // saved one back, so submitting the page must not wipe it.
            if (trim($_POST['green_token'] ?? '') !== '') {
                $vals['wa_green_token'] = trim($_POST['green_token']);
            }
        } else {
            $vals['wa_cloud_phone_id'] = trim($_POST['cloud_phone_id'] ?? '');
            $vals['wa_cloud_waba_id']  = trim($_POST['cloud_waba_id'] ?? '');
            if (trim($_POST['cloud_token'] ?? '') !== '') {
                $vals['wa_cloud_token'] = trim($_POST['cloud_token']);
                // When a token was last put in: a refusal from before it says nothing about it.
                try { $vals['wa_cloud_token_saved_at'] = (string)$db->query("SELECT NOW()")->fetchColumn(); } catch (\Throwable $_) {}
            }
        }
        // A dialling code, not a phone number. Somebody put the company's whole
        // WhatsApp number here once and every 07… number in the system stopped
        // being usable, with the error pointing at the number rather than here.
        $ccIn = preg_replace('/\D+/', '', $_POST['country_code'] ?? '') ?? '';
        if ($ccIn === '' || strlen($ccIn) > 4) {
            $ccBad = $ccIn;
            $ccIn  = '254';
        }
        $vals['wa_country_code'] = $ccIn;

        try {
            $st = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?,?)
                                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            foreach ($vals as $k => $v) $st->execute([$k, $v]);
            // The credentials themselves are never written to the log — only that
            // somebody changed them, and who.
            logActivity('update', 'settings', 0,
                'WhatsApp connection settings changed by ' . $me['name'] . ' (' . waProviderLabel($provider) . ')');
            setFlash(empty($ccBad) ? 'success' : 'warning',
                empty($ccBad)
                    ? 'Saved. Check the connection below.'
                    : 'Saved, but "' . e($ccBad) . '" is not a country code — that looks like a '
                      . 'phone number. Kenya is 254, and it has been set to that. '
                      . 'With the wrong value here, numbers typed as 07… cannot be used.');
        } catch (\Throwable $e) {
            error_log('wa connect save: ' . $e->getMessage());
            setFlash('error', 'Those settings could not be saved.');
        }
        redirect($back);
    }

    if ($action === 'fix_webhook') {
        // The secret goes BOTH in the address and as the provider's webhook
        // token. Apache on shared hosting commonly strips the Authorization
        // header unless a rewrite rule puts it back, and betting the whole
        // inbox on a header that may not survive the hop is not a bet worth
        // taking — the query string always arrives.
        $r = waDriverSetWebhook($webhookUrl, $hookSecret);
        logActivity('update', 'settings', 0,
            'WhatsApp receiving address repaired by ' . $me['name']
            . ($r['ok'] ? '.' : ' — failed: ' . $r['error']));
        setFlash($r['ok'] ? 'success' : 'error',
            $r['ok'] ? 'Done. The provider now delivers messages to this system.'
                     : ($r['error'] ?: 'The provider would not accept the address.'));
        redirect($back . '#receiving');
    }

    if ($action === 'cloud_subscribe') {
        // The step everyone is sent to the Meta dashboard to click. It is one
        // request, the system already holds the credentials for it, and until
        // it is done Meta delivers absolutely nothing -- not a message, not a
        // receipt -- while every other screen says the number is healthy.
        $r = waCloudSubscribeApp();
        logActivity('update', 'settings', 0,
            'WhatsApp: app subscribed to the business account by ' . $me['name']
            . ($r['ok'] ? '.' : ' — failed: ' . $r['error']));
        setFlash($r['ok'] ? 'success' : 'error',
            $r['ok'] ? 'Done. Meta will now deliver customers\' messages to this system.'
                     : ($r['error'] ?: 'Meta would not accept the subscription.'));
        redirect($back . '#receiving');
    }

    /* ── The display name: the gate behind error 131037 ────────────────────
       Meta refuses every message from a number with no approved display name.
       The two steps that clear it (ask for the name; register the number
       again once it is approved) are both Graph requests the system can make
       with the token it already holds, so they are made from here rather than
       leaving somebody to find them in WhatsApp Manager. */
    if ($action === 'cloud_name') {
        $name = trim((string)($_POST['display_name'] ?? ''));
        $r    = waCloudSubmitDisplayName($name);
        logActivity('update', 'settings', 0,
            'WhatsApp display name "' . $name . '" sent to Meta for review by ' . $me['name']
            . ($r['ok'] ? '.' : ' — refused: ' . $r['error']));
        if ($r['ok']) {
            // When it was asked for, so the page can say how long Meta has had it.
            try {
                $askedAt = (string)$db->query("SELECT NOW()")->fetchColumn();
                $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('wa_cloud_name_asked', ?)
                              ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
                   ->execute([json_encode(['name' => $name, 'at' => $askedAt], JSON_UNESCAPED_UNICODE)]);
            } catch (\Throwable $e) { error_log('wa name asked: ' . $e->getMessage()); }
        }
        setFlash($r['ok'] ? 'success' : 'error', $r['ok']
            ? 'Sent to Meta for review: "' . e($name) . '". Meta publishes no review time; most names are '
              . 'decided within two working days, and administrators are notified the moment it is.'
            : e($r['error']));
        redirect($back . '#sending');
    }

    if ($action === 'cloud_register') {
        // The PIN goes to Meta and nowhere else: not to the settings, not to
        // the log, not back into the form.
        $pin = preg_replace('/\D+/', '', (string)($_POST['pin'] ?? '')) ?? '';
        $r   = waCloudRegister($pin);
        logActivity('update', 'settings', 0,
            'WhatsApp number re-registered with Meta by ' . $me['name']
            . ($r['ok'] ? '.' : ' — failed: ' . $r['error']));
        setFlash($r['ok'] ? 'success' : 'error', $r['ok']
            ? 'The number is registered again. If the display name is approved, messages go from now on.'
            : e($r['error']));
        redirect($back . '#sending');
    }

    if ($action === 'cloud_retry') {
        // Messages Meta refused while the name was waiting (and other refusals
        // that a fix on the account clears), from the last seven days.
        $r = waRetryFailed($db, 50);
        logActivity('update', 'wa_messages', 0,
            'WhatsApp: refused messages sent again by ' . $me['name'] . ' — '
            . $r['sent'] . ' sent, ' . $r['failed'] . ' failed.');
        setFlash($r['failed'] ? 'warning' : 'success',
            $r['tried'] === 0 ? 'There was nothing waiting to be sent again.'
            : $r['sent'] . ' message' . ($r['sent'] === 1 ? '' : 's') . ' sent'
              . ($r['failed'] ? ', ' . $r['failed'] . ' still refused' . ($r['why'] !== '' ? ': ' . e($r['why']) : '.') : '.'));
        redirect($back . '#sending');
    }

    if ($action === 'cloud_find_waba') {
        $f = waCloudFindWaba();
        if ($f['ok']) {
            try {
                $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('wa_cloud_waba_id', ?)
                              ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
                   ->execute([$f['waba_id']]);
                logActivity('update', 'settings', 0,
                    'WhatsApp business account id set to ' . $f['waba_id'] . ' (' . $f['how'] . ') by ' . $me['name'] . '.');
                setFlash('success', 'Found and saved the business account id ' . e($f['waba_id']) . ', ' . e($f['how']) . '.');
            } catch (\Throwable $e) {
                setFlash('error', 'The business account id was found but could not be saved.');
            }
        } else {
            setFlash('error', e($f['error']));
        }
        redirect($back . '#receiving');
    }

    if ($action === 'auto') {
        $days = array_values(array_filter(array_map('intval', (array)($_POST['days'] ?? []))));
        $hhmm = function (string $v, string $fallback): string {
            return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', trim($v)) ? trim($v) : $fallback;
        };
        $vals = [
            // Off unless the box is ticked. A feature that talks to customers
            // should never arrive switched on because a form was submitted.
            'wa_auto_enabled'   => !empty($_POST['enabled']) ? '1' : '0',
            'wa_auto_grace'     => (string)max(1, min(180, (int)($_POST['grace'] ?? 10))),
            'wa_auto_handover'  => (string)max(5, min(1440,(int)($_POST['handover'] ?? 60))),
            'wa_auto_gap'       => (string)max(5, min(600, (int)($_POST['gap'] ?? 45))),
            'wa_auto_daily'     => (string)max(5, min(200, (int)($_POST['daily'] ?? 40))),
            'wa_auto_open'      => $hhmm($_POST['open'] ?? '', '08:00'),
            'wa_auto_close'     => $hhmm($_POST['close'] ?? '', '18:00'),
            'wa_auto_days'      => $days ? implode(',', $days) : '1,2,3,4,5,6',
            'wa_auto_signature' => mb_substr(trim($_POST['signature'] ?? ''), 0, 160),
        ];
        try {
            $st = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?,?)
                                ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
            foreach ($vals as $k => $v) $st->execute([$k, $v]);
            logActivity('update', 'settings', 0,
                'WhatsApp automatic replies ' . ($vals['wa_auto_enabled'] === '1' ? 'switched ON' : 'switched OFF')
                . ' by ' . $me['name'] . '.');
            setFlash('success', $vals['wa_auto_enabled'] === '1'
                ? 'Saved. Karl will answer customers nobody has got to.'
                : 'Saved. Karl will not reply to customers.');
        } catch (\Throwable $e) {
            error_log('wa auto save: ' . $e->getMessage());
            setFlash('error', 'Those settings could not be saved.');
        }
        redirect($back . '#autoreply');
    }

    // Message templates for the official API (_meta_templates.php).
    if (in_array($action, ['meta_tpl_submit', 'meta_tpl_sync', 'meta_tpl_toggle'], true)) {
        require_once __DIR__ . '/_meta_templates.php';
        if ($action === 'meta_tpl_toggle') {
            $on = !empty($_POST['on']) ? '1' : '0';
            $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('wa_meta_templates_on', ?)
                          ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$on]);
            logActivity('update', 'settings', 0, 'WhatsApp templates for messages outside the 24-hour window ' . ($on === '1' ? 'switched on' : 'switched off') . ' by ' . $me['name'] . '.');
            setFlash('success', $on === '1' ? 'Automatic messages will use the approved templates.' : 'Templates switched off: automatic messages go as plain text only.');
        } elseif ($action === 'meta_tpl_sync') {
            $r = waMetaSync($db);
            $fix = null;
            if (!$r['ok'] && !empty($r['wrong_target'])) {
                // The business account id was refused: find the right one once, then read again.
                $fix = waMetaRepairTarget($db);
                if ($fix['fixed']) $r = waMetaSync($db, $fix['waba_id']);
            }
            $note = $fix && $fix['fixed'] ? ' The WhatsApp Business Account ID ' . (!empty($fix['saved']) ? 'was corrected to ' : 'should be ') . $fix['waba_id']
                                          . ($fix['was'] !== '' ? ' (it was ' . $fix['was'] . ')' : '')
                                          . (!empty($fix['saved']) ? '.' : ', but it could not be saved: enter it in the Official API settings below.') : '';
            setFlash($r['ok'] ? 'success' : 'error', $r['ok']
                ? 'Template statuses refreshed from Meta.' . $note
                : 'Could not read the templates from Meta: ' . ($fix && !$fix['fixed'] ? $fix['error'] : $r['error']));
        } else {
            $keys = ($_POST['tkey'] ?? '') === 'all' ? array_keys(waMetaCatalog()) : array_intersect([(string)($_POST['tkey'] ?? '')], array_keys(waMetaCatalog()));
            $ok = []; $bad = []; $fix = null; $target = null; $refused = [];
            foreach ($keys as $tk) {
                $lbl = waMetaCatalog()[$tk]['label'];
                $r = waMetaSubmit($db, $tk, $target);
                // Meta refused the business account id: find the right one once
                // (not once per template), and send again to it.
                if (!$r['ok'] && !empty($r['wrong_target']) && $fix === null) {
                    $fix = waMetaRepairTarget($db);
                    if ($fix['fixed']) {
                        $target = $fix['waba_id'];
                        $r = waMetaSubmit($db, $tk, $target);
                    }
                }
                if ($r['ok'])                                 $ok[] = $lbl;
                elseif (!empty($r['wrong_target']) && $fix)   $refused[] = $lbl;
                else                                          $bad[] = $lbl . ': ' . $r['error'];
            }
            $fixNote = $fix && $fix['fixed'] ? 'The WhatsApp Business Account ID ' . (!empty($fix['saved']) ? 'was corrected to ' : 'should be ') . $fix['waba_id']
                                             . ($fix['was'] !== '' ? ' (it was ' . $fix['was'] . ', which Meta would not accept)' : '')
                                             . (!empty($fix['saved']) ? '. ' : ', but it could not be saved: enter it in the Official API settings below. ') : '';
            $refusedNote = $refused ? 'Not sent (' . implode(', ', $refused) . '): ' . ($fix && !$fix['fixed'] ? $fix['error'] : 'Meta would not accept the business account.') . ' ' : '';
            logActivity('update', 'settings', 0, 'WhatsApp templates submitted to Meta by ' . $me['name'] . ': ' . ($ok ? implode(', ', $ok) : 'none')
                . ($refused ? '; refused: ' . implode(', ', $refused) : '') . ($bad ? '; failed: ' . implode('; ', $bad) : '') . '.');
            setFlash(($bad || $refused) ? ($ok ? 'warning' : 'error') : 'success',
                     trim($fixNote
                     . ($ok ? 'Sent to Meta for review: ' . implode(', ', $ok) . '. Approval usually takes minutes to a day. ' : '')
                     . $refusedNote
                     . ($bad ? 'Not accepted: ' . implode('; ', $bad) : '')));
        }
        redirect($back . '#templates');
    }

    if ($action === 'logout') {
        $r = waDriverLogout();
        logActivity('update', 'settings', 0, 'WhatsApp phone unlinked by ' . $me['name'] . '.');
        setFlash($r['ok'] ? 'success' : 'error',
            $r['ok'] ? 'The phone has been unlinked. Scan again to connect a different one.'
                     : ($r['error'] ?: 'The phone could not be unlinked.'));
        redirect($back);
    }

    if ($action === 'template') {
        $id    = (int)($_POST['template_id'] ?? 0);
        $title = trim($_POST['title'] ?? '');
        $body  = trim($_POST['body'] ?? '');
        if ($title === '' || $body === '') {
            setFlash('error', 'A quick reply needs both a name and a message.');
        } else {
            try {
                if ($id > 0) {
                    $db->prepare("UPDATE wa_templates SET title=?, body=? WHERE id=?")
                       ->execute([mb_substr($title, 0, 80), $body, $id]);
                } else {
                    $db->prepare("INSERT INTO wa_templates (title, body, created_by) VALUES (?,?,?)")
                       ->execute([mb_substr($title, 0, 80), $body, (int)$me['id']]);
                }
                setFlash('success', 'Quick reply saved.');
            } catch (\Throwable $e) { setFlash('error', 'That could not be saved.'); }
        }
        redirect($back . '#replies');
    }

    if ($action === 'template_delete' && waCanAdmin()) {
        try { $db->prepare("DELETE FROM wa_templates WHERE id=?")->execute([(int)($_POST['template_id'] ?? 0)]); }
        catch (\Throwable $_) {}
        setFlash('success', 'Quick reply removed.');
        redirect($back . '#replies');
    }
}

$cfg       = waConfig();
$provider  = waProvider();
$status    = waConfigured() ? waDriverStatus(false)
                            : ['state' => 'unconfigured', 'label' => 'Not set up', 'qr' => null,
                               'phone' => '', 'detail' => 'Enter the connection details below to begin.'];
$templates = waTemplates($db);

// Sending and receiving fail independently, and only one of them is visible
// from the status band above. This is the other half.
$hook = waConfigured() ? waDriverWebhook()
                       : ['known' => false, 'url' => '', 'token_set' => false,
                          'incoming' => false, 'error' => '', 'cloud' => false,
                          'subscribed' => false, 'apps' => [], 'verified_at' => '',
                          'last_callback_at' => ''];

/* A business account id that is not one. Meta answers "(#100) Tried accessing
   nonexisting field (subscribed_apps)" when the id saved is something else,
   nearly always the phone number id copied from beside it on Meta's page. The
   right id can be found (waCloudFindWaba checks each answer against Meta), so
   it is found and saved here, once, and the page reloads to read from it. If
   it cannot be found yet, the panel says why and offers to look again. */
$wabaFindErr = '';
if ($provider === 'cloud' && waConfigured() && $_SERVER['REQUEST_METHOD'] === 'GET'
    && !$hook['known'] && (($cfg['waba_id'] ?? '') === '' || !empty($hook['not_waba']))) {
    $f = waCloudFindWaba();
    if ($f['ok'] && $f['waba_id'] !== ($cfg['waba_id'] ?? '')) {
        try {
            $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('wa_cloud_waba_id', ?)
                          ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
               ->execute([$f['waba_id']]);
            $was = ($cfg['waba_id'] ?? '') !== '' ? ' (it was ' . $cfg['waba_id'] . ', which is not a business account)' : '';
            logActivity('update', 'settings', 0,
                'WhatsApp business account id corrected to ' . $f['waba_id'] . ', found ' . $f['how'] . $was . '.');
            setFlash('success', 'The business account id has been corrected to ' . e($f['waba_id'])
                . ', found ' . e($f['how']) . e($was) . '.');
            redirect(BASE_URL . '/modules/whatsapp/connect.php#receiving');
        } catch (\Throwable $e) {
            error_log('wa waba repair: ' . $e->getMessage());
        }
    }
    $wabaFindErr = $f['ok'] ? '' : $f['error'];
}

// Proof outranks settings. A customer's message that Meta delivered for this
// number in the last fortnight (written down by api/receive.php, on the
// database clock) means receiving works, whatever the subscription check
// managed to read.
$cloudMsgAt   = !empty($hook['cloud']) ? trim((string)getSetting('wa_cloud_msg_at', '')) : '';
$cloudMsgLive = false;
if ($cloudMsgAt !== '') {
    try {
        $dbNow        = (string)$db->query("SELECT NOW()")->fetchColumn();
        $cloudMsgLive = strtotime($cloudMsgAt) > strtotime($dbNow) - 14 * 86400;
    } catch (\Throwable $_) {}
}

/**
 * Whether receiving works — asked differently of each provider, because the
 * two fail in different places.
 *
 * The bridge publishes the address it was given, so it can simply be compared.
 * Meta does not, which used to end the enquiry: the panel reported "messages
 * are NOT reaching this system" permanently, on every Meta connection, working
 * or not. That is worse than no light at all — a warning that is always on
 * teaches everyone to ignore it, and the day receiving really breaks it says
 * exactly what it said the day before.
 *
 * So for Meta the question becomes the one that can be answered: is an app
 * subscribed to the business account (without which nothing is delivered), and
 * has Meta in fact called us.
 */
$waCalledAt  = $hook['cloud'] ? trim((string)$hook['last_callback_at']) : '';
$waCalledKnd = $waCalledAt !== '' ? trim((string)getSetting('wa_last_callback_kind', '')) : '';

if (!empty($hook['cloud'])) {
    $hookPointsHere = ($hook['known'] && !empty($hook['subscribed'])) || $cloudMsgLive;
    // A real customer message having landed is proof; the handshake alone is
    // good evidence. Either will do, and both beat reading settings.
    $hookOk   = $cloudMsgLive
             || ($hookPointsHere && ($waCalledKnd === 'message' || $hook['verified_at'] !== ''));
    // Subscribed and verified but nothing has ever arrived is not a failure —
    // it is a connection nobody has written to yet, and saying "broken" would
    // be a lie an hour after setup.
    $hookWait = $hookPointsHere && !$hookOk;
} else {
    $hookPointsHere = $hook['known'] && $hook['url'] !== ''
        && str_starts_with(rtrim($hook['url'], '/'), rtrim($plainHook, '/'));
    $hookOk   = $hookPointsHere && $hook['incoming'] && ($hook['token_set'] || str_contains($hook['url'], 'k='));
    $hookWait = false;
}

$lastIn = null;
try {
    $lastIn = $db->query("SELECT sent_at FROM wa_messages WHERE direction='in'
                            ORDER BY id DESC LIMIT 1")->fetchColumn() ?: null;
} catch (\Throwable $_) {}

// The display name is the whole of error 131037, and it has nothing to do with
// the message that trips it. Read once here so the page can warn before
// anybody writes to a customer and watches it bounce.
$cloudNum = ($provider === 'cloud' && waConfigured()) ? waCloudNumberInfo() : null;

// Meta's last decision on a display name, as its webhook delivered it.
$nameUpd = json_decode((string)getSetting('wa_cloud_name_update', ''), true);
$nameUpd = is_array($nameUpd) ? $nameUpd : [];
// Waiting on Meta, or approved and one step from sending: amber, not red.
$nameInHand = $cloudNum !== null && (
       ($cloudNum['name_status'] ?? '') === 'PENDING_REVIEW'
    || ($cloudNum['new_status'] ?? '') === 'PENDING_REVIEW'
    || ($nameUpd['decision'] ?? '') === 'APPROVED');

$tone = match ($status['state']) {
    'connected' => 'ok',
    'scan', 'starting' => 'wait',
    // A display name under review is a queue, not a breakage: there is nothing
    // to fix and it clears itself. Amber says that; red would send somebody
    // looking for a fault that does not exist.
    'blocked'   => ($nameInHand && !waAuthTrouble()) ? 'wait' : 'bad',
    default     => 'bad',
};

$pageTitle = 'WhatsApp Connection';
include __DIR__ . '/../../includes/header.php';
?>
<style>
.wc-head{display:flex;align-items:center;justify-content:space-between;flex-wrap:wrap;gap:12px;margin-bottom:20px}
.wc-head h1{font-size:21px;font-weight:700;color:var(--text);margin:0;display:flex;align-items:center;gap:10px}
.wc-head h1 i{width:38px;height:38px;border-radius:10px;background:#dcfce7;display:flex;
    align-items:center;justify-content:center;font-size:17px;color:#16a34a}

.wc-card{background:var(--surface);border:1px solid var(--border);border-radius:var(--r-lg);
    box-shadow:var(--sh);margin-bottom:20px;overflow:hidden}
.wc-card>header{padding:14px 18px;border-bottom:1px solid var(--border);display:flex;
    align-items:center;justify-content:space-between;gap:10px}
.wc-card>header h2{font-size:14px;font-weight:700;margin:0;color:var(--text);display:flex;align-items:center;gap:8px}
.wc-body{padding:18px}

/* The status band. Colour is never the only signal — every state says its name. */
.wc-state{display:flex;align-items:center;gap:14px;padding:16px 18px;border-radius:var(--r-lg);
    border:1px solid;margin-bottom:6px}
.wc-state .dot{width:11px;height:11px;border-radius:50%;flex-shrink:0}
.wc-state b{display:block;font-size:14px}
.wc-state span{font-size:12.5px;opacity:.9}
.wc-state.ok  {background:#f0fdf4;border-color:#bbf7d0;color:#14532d}
.wc-state.ok   .dot{background:#16a34a;box-shadow:0 0 0 4px rgba(22,163,74,.18)}
.wc-state.wait{background:#fffbeb;border-color:#fde68a;color:#78350f}
.wc-state.wait .dot{background:#d97706;box-shadow:0 0 0 4px rgba(217,119,6,.18)}
.wc-state.bad {background:#fef2f2;border-color:#fecaca;color:#7f1d1d}
.wc-state.bad  .dot{background:#dc2626;box-shadow:0 0 0 4px rgba(220,38,38,.18)}

.wc-qr{display:flex;gap:26px;align-items:flex-start;flex-wrap:wrap}
.wc-qr-box{width:250px;height:250px;border:1px solid var(--border);border-radius:14px;background:#fff;
    display:flex;align-items:center;justify-content:center;flex-shrink:0;position:relative;overflow:hidden}
.wc-qr-box img{width:100%;height:100%;object-fit:contain;padding:10px}
.wc-qr-box .ph{text-align:center;color:var(--text-3);font-size:12.5px;padding:18px}
.wc-steps{flex:1;min-width:260px}
.wc-steps ol{margin:0;padding-left:20px;font-size:13.5px;color:var(--text-2);line-height:2}
.wc-steps ol b{color:var(--text)}

.wc-field{margin-bottom:14px}
.wc-field label{display:block;font-size:12.5px;font-weight:600;color:var(--text);margin-bottom:5px}
.wc-field .hint{font-size:11.5px;color:var(--text-3);margin-top:4px}
.wc-pick{display:grid;grid-template-columns:repeat(auto-fit,minmax(260px,1fr));gap:12px;margin-bottom:18px}
.wc-opt{border:2px solid var(--border);border-radius:12px;padding:14px;cursor:pointer;transition:.15s;background:var(--surface)}
.wc-opt:hover{border-color:var(--brand)}
.wc-opt.on{border-color:var(--brand);background:var(--brand-soft)}
.wc-opt b{display:block;font-size:13.5px;color:var(--text);margin-bottom:3px}
.wc-opt span{font-size:11.5px;color:var(--text-2);line-height:1.5;display:block}
.wc-opt input{margin-right:7px}

.wc-hook{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.wc-copy-label{display:block;font-size:12.5px;font-weight:600;margin-bottom:5px;color:var(--text)}
.wc-step-note{background:var(--surface-alt);border:1px solid var(--border);border-radius:8px;
    padding:11px 13px;font-size:12.5px;color:var(--text-2);line-height:1.6}
.wc-h3{font-size:13px;font-weight:700;color:var(--text);margin:20px 0 8px}
.wc-steps{margin:0;padding-left:18px;font-size:12.5px;color:var(--text-2);line-height:1.7}
.wc-steps li{margin-bottom:7px}
.wc-steps code{font-size:11.5px;background:var(--surface-alt);padding:1px 5px;border-radius:4px}
.wc-verify{display:flex;gap:9px;align-items:flex-start;border-radius:8px;padding:10px 12px;
    font-size:12.5px;line-height:1.6}
.wc-verify.ok{background:rgba(37,211,102,.10);border:1px solid rgba(37,211,102,.35);color:var(--text)}
.wc-verify.wait{background:rgba(234,179,8,.10);border:1px solid rgba(234,179,8,.35);color:var(--text)}
.wc-verify i{margin-top:2px}
.wc-hook code{flex:1;min-width:240px;background:var(--surface-alt);border:1px solid var(--border);
    border-radius:8px;padding:9px 12px;font-size:12px;color:var(--text);word-break:break-all}

.wc-tpl{display:flex;gap:12px;align-items:flex-start;padding:12px 0;border-top:1px solid var(--border)}
.wc-tpl:first-child{border-top:0}
.wc-tpl-b{flex:1;min-width:0}
.wc-tpl-b b{font-size:13px;color:var(--text);display:block}
.wc-tpl-b p{font-size:12.5px;color:var(--text-2);margin:3px 0 0;white-space:pre-wrap}

[data-theme="dark"] .wc-state.ok  {background:rgba(22,163,74,.12);border-color:#166534;color:#86efac}
[data-theme="dark"] .wc-state.wait{background:rgba(217,119,6,.12);border-color:#92400e;color:#fcd34d}
[data-theme="dark"] .wc-state.bad {background:rgba(220,38,38,.12);border-color:#991b1b;color:#fca5a5}
[data-theme="dark"] .wc-head h1 i{background:rgba(22,163,74,.18)}
[data-theme="dark"] .wc-qr-box{background:#fff}

/* The display-name steps on the Sending card */
.wc-fix{display:grid;gap:10px}
.wc-fix-step{display:flex;gap:12px;padding:13px 14px;border:1px solid var(--border);border-radius:12px;background:var(--surface)}
.wc-fix-step.now{border-color:rgba(var(--brand-rgb),.5);box-shadow:0 0 0 3px rgba(var(--brand-rgb),.08)}
.wc-fix-step .n{flex:0 0 26px;width:26px;height:26px;border-radius:50%;display:flex;align-items:center;justify-content:center;
    font-size:12px;font-weight:800;background:var(--brand-soft);color:var(--brand)}
.wc-fix-step.done .n{background:#16a34a;color:#fff}
.wc-fix-step .b{flex:1;min-width:0}
.wc-fix-step b{display:block;font-size:13.5px;color:var(--text)}
.wc-fix-step p{margin:3px 0 9px;font-size:12.5px;color:var(--text-2);line-height:1.55}
.wc-inline{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.wc-inline .form-control{flex:1 1 220px;max-width:340px}
.wc-inline .wc-pin{flex:0 0 150px;letter-spacing:.3em}
.wc-fix-meta{font-size:12px;color:var(--text-3);margin-top:6px;line-height:1.5}
.wc-slow ol{margin:8px 0 10px;padding-left:20px}
.wc-slow li{margin-bottom:5px}
.wc-ticket{font-family:ui-monospace,SFMono-Regular,Menlo,monospace;font-size:12px;resize:vertical}
.wc-more{margin-top:12px;border:1px solid var(--border);border-radius:12px;padding:10px 14px}
.wc-more summary{cursor:pointer;font-size:13px;font-weight:600;color:var(--text)}
.wc-more[open] summary{margin-bottom:8px}
[data-theme="dark"] .wc-fix-step .n{color:#93c5fd}
[data-theme="dark"] .wc-fix-step.done .n{color:#fff}
</style>

<div class="wc-head">
    <h1><i class="fab fa-whatsapp"></i>WhatsApp Connection</h1>
    <a href="<?= BASE_URL ?>/modules/whatsapp/index.php" class="btn btn-sm btn-outline-secondary">
        <i class="fa fa-inbox me-1"></i>Open the inbox</a>
</div>

<div class="wc-card">
    <header>
        <h2><i class="fa fa-plug" style="color:#16a34a"></i>Status</h2>
        <span style="font-size:11.5px;color:var(--text-3)"><?= e(waProviderLabel()) ?></span>
    </header>
    <div class="wc-body">
        <div class="wc-state <?= $tone ?>" id="waState">
            <span class="dot"></span>
            <div>
                <b id="waStateLabel"><?= e($status['label']) ?><?=
                    $status['phone'] ? ' — ' . e($status['phone']) : '' ?></b>
                <span id="waStateDetail"><?= e($status['detail']) ?></span>
            </div>
        </div>

        <?php if ($provider === 'green' && waConfigured()): ?>
        <div class="wc-qr" style="margin-top:18px" id="waQrWrap">
            <div class="wc-qr-box" id="waQrBox">
                <div class="ph" id="waQrPh">
                    <?php if ($status['state'] === 'connected'): ?>
                        <i class="fa fa-circle-check" style="font-size:30px;color:#16a34a"></i>
                        <div style="margin-top:10px">Already linked.<br>No code is needed.</div>
                    <?php else: ?>
                        <i class="fa fa-spinner fa-spin" style="font-size:22px"></i>
                        <div style="margin-top:10px">Fetching the code…</div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="wc-steps">
                <b style="font-size:13.5px;color:var(--text)">Linking the company phone</b>
                <ol>
                    <li>Open <b>WhatsApp</b> on the company phone.</li>
                    <li>Tap <b>Settings → Linked devices</b>.</li>
                    <li>Tap <b>Link a device</b>.</li>
                    <li>Point it at the code on the left.</li>
                </ol>
                <p style="font-size:12px;color:var(--text-3);margin-top:10px">
                    The code changes every few seconds and refreshes itself — there is no need
                    to reload the page. Once it is linked, everyone with WhatsApp rights can
                    send from their own login and the phone can go back in a drawer.
                </p>
                <?php if ($status['state'] === 'connected'): ?>
                <form method="post" class="mt-2"
                      onsubmit="return confirm('Unlink the phone? Nobody will be able to send until it is scanned again.')">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="logout">
                    <button class="btn btn-sm btn-outline-danger">
                        <i class="fa fa-link-slash me-1"></i>Unlink this phone</button>
                </form>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<div class="wc-card" id="receiving">
    <header>
        <h2><i class="fa fa-inbox" style="color:#2563eb"></i>Receiving</h2>
        <span style="font-size:11.5px;color:var(--text-3)">
            <?= $lastIn ? 'Last message in ' . e(fmtDate($lastIn, 'd M Y, H:i')) : 'Nothing received yet' ?></span>
    </header>
    <div class="wc-body">
        <?php // Being linked is what lets the yard SEND. Receiving is a separate
              // setting on the provider's side, and a connection can look perfect
              // while every incoming message is thrown away. ?>
        <div class="wc-state <?= $hookOk ? 'ok' : ($hookWait ? 'wait' : 'bad') ?>" style="margin-bottom:14px">
            <span class="dot"></span>
            <div>
                <b><?= $hookOk   ? 'Messages are being delivered here'
                     : ($hookWait ? 'Set up correctly — nothing has arrived yet'
                                  : 'Messages are NOT reaching this system') ?></b>
                <span>
                <?php if (!waConfigured()): ?>
                    Set the connection up first.

                <?php elseif (!empty($hook['cloud'])): ?>
                    <?php /* Meta's own callback address is held against the app and
                             cannot be read back. Everything stated here is read from
                             Meta or written down by this system's own webhook, so the
                             panel is never guessing and never permanently wrong. */ ?>
                    <?php if ($cloudMsgLive): ?>
                        Meta is delivering customers' messages here &mdash; the last arrived on
                        <strong><?= e(fmtDate($cloudMsgAt, 'j M Y, H:i')) ?></strong>.
                        <?php if (!$hook['known']): ?>
                            <br><small>The subscription check itself could not run
                            (<?= e($hook['error'] ?: 'no reason given') ?>)<?= $wabaFindErr !== '' ? ': ' . e($wabaFindErr) : '' ?>.
                            Receiving is not affected.</small>
                        <?php endif; ?>
                    <?php elseif (!$hook['known']): ?>
                        <?php if (!empty($hook['not_waba'])): ?>
                            The id saved as the <strong>business account id</strong> is not a business
                            account &mdash; usually it is the phone number id, which sits beside it on
                            Meta's page &mdash; so Meta cannot be asked whether it delivers here.
                        <?php else: ?>
                            Meta would not answer when asked whether anything is subscribed to
                            the business account: <?= e($hook['error'] ?: 'no reason given.') ?>
                        <?php endif; ?>
                        <?= $wabaFindErr !== '' ? '<br><small>Looking it up: ' . e($wabaFindErr) . '</small>' : '' ?>
                    <?php elseif (!$hook['subscribed']): ?>
                        <strong>No app is subscribed to the business account</strong>, so Meta
                        delivers nothing at all — not a customer's message, not a delivery
                        receipt. The number itself is fine; this one switch is the whole fault,
                        and the button below throws it.
                    <?php elseif ($waCalledKnd === 'message'): ?>
                        Meta is subscribed via
                        <strong><?= e($hook['apps'] ? implode(', ', $hook['apps']) : 'this app') ?></strong>
                        and last delivered a customer's message on
                        <strong><?= e(date('j M Y, H:i', strtotime($waCalledAt))) ?></strong>.
                    <?php elseif ($hook['verified_at'] !== ''): ?>
                        Meta is subscribed via
                        <strong><?= e($hook['apps'] ? implode(', ', $hook['apps']) : 'this app') ?></strong>
                        and verified this address on
                        <?= e(date('j M Y, H:i', strtotime($hook['verified_at']))) ?>.
                        <?= $waCalledAt !== ''
                              ? 'It last called on ' . e(date('j M Y, H:i', strtotime($waCalledAt)))
                                . ($waCalledKnd === 'receipt'
                                     ? ', though only with delivery receipts so far — if customers are '
                                       . 'writing and not appearing, the messages field is not ticked '
                                       . 'under Configuration → Webhooks → Manage.'
                                     : '.')
                              : 'No customer has written yet.' ?>
                    <?php elseif ($waCalledAt !== ''): ?>
                        Meta has called this address — last on
                        <strong><?= e(date('j M Y, H:i', strtotime($waCalledAt))) ?></strong> —
                        but the verification handshake was never recorded here. Press
                        <em>Verify and save</em> once in the app dashboard so this is certain
                        rather than inferred.
                    <?php else: ?>
                        The app is subscribed, but Meta has never called this address. Paste the
                        callback below into <em>WhatsApp → Configuration → Webhooks</em>
                        and press <em>Verify and save</em>.
                    <?php endif; ?>

                <?php elseif (!$hook['known']): ?>
                    <?= e($hook['error'] ?: 'The provider would not say where it is sending.') ?>
                <?php elseif ($hook['url'] === ''): ?>
                    The provider has no address at all, so replies go nowhere.
                <?php elseif (!$hookPointsHere): ?>
                    The provider is sending to <code><?= e($hook['url']) ?></code>, which is not this system.
                <?php elseif (!$hook['incoming']): ?>
                    The address is right, but incoming messages are switched off at the provider.
                <?php elseif (!$hook['token_set']): ?>
                    The address is right but carries no token, so this system refuses the calls.
                <?php else: ?>
                    The provider is pointed here and incoming messages are switched on.
                <?php endif; ?>
                </span>
            </div>
        </div>

        <?php if (waConfigured() && !$hookOk && waProvider() === 'green'): ?>
        <form method="post" class="d-flex gap-2 align-items-center flex-wrap">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="fix_webhook">
            <button class="btn btn-primary btn-sm">
                <i class="fa fa-wrench me-1"></i>Point the provider at this system</button>
            <span style="font-size:12px;color:var(--text-2)">
                Sets the address and the token at the provider, and switches incoming
                messages on. Nothing on the phone changes and no re-scan is needed.</span>
        </form>
        <?php endif; ?>

        <?php /* The one repair that can be made from here for the official API.
                 Meta's dashboard puts this on a different page from the callback,
                 which is why it is the step that gets missed. */ ?>
        <?php if (waConfigured() && !empty($hook['cloud']) && !$hook['known']
                  && (!empty($hook['not_waba']) || ($cfg['waba_id'] ?? '') === '')): ?>
        <form method="post" class="d-flex gap-2 align-items-center flex-wrap" style="margin-bottom:10px">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="cloud_find_waba">
            <button class="btn btn-primary btn-sm">
                <i class="fa fa-magnifying-glass me-1"></i>Find the business account id</button>
            <span style="font-size:12px;color:var(--text-2)">
                Asks Meta which business account this number belongs to and saves it. It is
                also picked up by itself from the next message a customer sends.</span>
        </form>
        <?php endif; ?>

        <?php if (waConfigured() && !empty($hook['cloud']) && $hook['known'] && !$hook['subscribed']): ?>
        <form method="post" class="d-flex gap-2 align-items-center flex-wrap">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="cloud_subscribe">
            <button class="btn btn-primary btn-sm">
                <i class="fa fa-bolt me-1"></i>Subscribe this app to the business account</button>
            <span style="font-size:12px;color:var(--text-2)">
                One request to Meta. Nothing about the number changes and no customer
                notices. The token needs <code>whatsapp_business_management</code>.</span>
        </form>
        <?php endif; ?>

        <div style="margin-top:14px">
            <label style="display:block;font-size:12.5px;font-weight:600;margin-bottom:5px">
                The address to set by hand, if you prefer</label>
            <div class="wc-hook">
                <code id="waHook"><?= e($webhookUrl) ?></code>
                <button type="button" class="btn btn-sm btn-outline-secondary" onclick="waCopyHook(this)">
                    <i class="fa fa-copy me-1"></i>Copy</button>
            </div>
            <div class="hint" style="font-size:11.5px;color:var(--text-3);margin-top:4px">
                The secret on the end is what proves a caller really is the provider —
                without it anyone who found this address could invent a message from a customer.
            </div>
        </div>
    </div>
</div>
<?php /* ─────────────────────────────────────────────────────────────────────────
         Sending, for the official API only.

         Error 131037 — "WhatsApp provided number needs display name approval
         before message can be sent" — arrives at the worst possible moment: a
         member of staff types a reply to a customer, presses send, and gets a
         parenthesised number back. Nothing about the message is wrong and no
         retry will ever work, because the gate is a one-off review on Meta's
         side of a field nobody on this side has looked at.

         It is readable in advance, so it is read in advance, and it is stated
         here next to what to do about it rather than discovered by failing.
         ───────────────────────────────────────────────────────────────────── */ ?>
<?php if ($provider === 'cloud' && waConfigured() && $cloudNum !== null): ?>
<div class="wc-card" id="sending">
    <header>
        <h2><i class="fa fa-paper-plane" style="color:#16a34a"></i>Sending</h2>
        <?php if ($cloudNum['ok'] && $cloudNum['display_number'] !== ''): ?>
        <span style="font-size:11.5px;color:var(--text-3)">
            From <?= e($cloudNum['display_number']) ?></span>
        <?php endif; ?>
    </header>
    <div class="wc-body">
        <?php
            // Where the display name stands, from Meta (read now) and from its
            // last decision (delivered on the webhook). An approval in hand
            // outranks an old rejection; a new request in review outranks both.
            $decision  = strtoupper((string)($nameUpd['decision'] ?? ''));
            $isPending = $cloudNum['name_status'] === 'PENDING_REVIEW' || $cloudNum['new_status'] === 'PENDING_REVIEW';
            $approved  = !$isPending && $decision === 'APPROVED';
            $rejected  = !$isPending && !$approved && ($decision === 'REJECTED' || $cloudNum['name_status'] === 'DECLINED');
            $askedName = $cloudNum['new_name'] !== '' ? $cloudNum['new_name'] : (string)($nameUpd['name'] ?? '');
            $suggest   = $askedName !== '' ? $askedName : $cloudNum['name'];
            $decidedAt = !empty($nameUpd['at']) ? fmtDate($nameUpd['at'], 'j M Y, H:i') : '';
            $rejWhy    = [
                'NAME_FORMAT_UNACCEPTABLE'  => 'the way it is written is not accepted (capitals, punctuation or emoji)',
                'NAME_NOT_CONSISTENT'       => 'it does not match the business as it appears publicly',
                'NAME_ENDCLIENT_NOTRELATED' => 'it is not related to the business that owns the account',
                'NAME_INDIVIDUAL_ISSUE'     => 'it reads as a person\'s name rather than the business',
                'NAME_EMPLOYEE_ISSUE'       => 'it reads as an employee\'s name rather than the business',
                'UNKNOWN'                   => 'Meta gave no reason; its support team can say',
            ][strtoupper((string)($nameUpd['reason'] ?? ''))] ?? '';
            // Messages refused in the last week that a fix on the account clears.
            $refused = waRetryableCount($db);

            /* When the name went to Meta: recorded on submission, or (for one
               submitted before that was recorded) the activity log's entry. */
            $askedAt = '';
            $askedRec = json_decode((string)getSetting('wa_cloud_name_asked', ''), true);
            if (is_array($askedRec) && !empty($askedRec['at'])) {
                $askedAt = (string)$askedRec['at'];
            } elseif ($isPending) {
                try {
                    $askedAt = (string)($db->query("SELECT created_at FROM audit_logs
                                                     WHERE module = 'settings'
                                                       AND details LIKE 'WhatsApp display name \"%\" sent to Meta for review by %'
                                                       AND details NOT LIKE '%refused:%'
                                                  ORDER BY id DESC LIMIT 1")->fetchColumn() ?: '');
                } catch (\Throwable $_) { $askedAt = ''; }
            }
            $todayDb  = (string)($db->query("SELECT CURDATE()")->fetchColumn() ?: date('Y-m-d'));
            $waitDays = 0; $waitWork = 0;
            if ($isPending && $askedAt !== '') {
                $from = new DateTimeImmutable(substr($askedAt, 0, 10));
                $to   = new DateTimeImmutable($todayDb);
                $waitDays = max(0, (int)$from->diff($to)->format('%r%a'));
                for ($d = $from->modify('+1 day'); $d <= $to; $d = $d->modify('+1 day')) {
                    if ((int)$d->format('N') <= 5) $waitWork++;   // Monday to Friday
                }
            }
            $slow = $isPending && $waitWork >= 2;
            // Meta allows 14 days from an approval to re-register the number.
            $regBy = ($approved && !empty($nameUpd['at']))
                ? (new DateTimeImmutable(substr((string)$nameUpd['at'], 0, 10)))->modify('+14 days')->format('j M Y') : '';

            $snd = !$cloudNum['ok'] ? 'bad'
                 : ($cloudNum['can_send'] ? 'ok'
                 : (($isPending || $approved) ? 'wait' : 'bad'));

            /** Step 1's form: ask Meta to review a name. */
            $nameForm = static function (string $value): void { ?>
                <form method="post" class="wc-inline">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="cloud_name">
                    <input type="text" name="display_name" class="form-control form-control-sm" value="<?= e($value) ?>"
                           minlength="3" maxlength="60" required aria-label="Display name" placeholder="The business name customers know">
                    <button class="btn btn-sm btn-primary"><i class="fa fa-paper-plane me-1"></i>Submit to Meta for review</button>
                </form>
            <?php };
            /** Step 3's form: register the number again, with its PIN. */
            $registerForm = static function (bool $primary): void { ?>
                <form method="post" class="wc-inline">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="cloud_register">
                    <input type="password" name="pin" class="form-control form-control-sm wc-pin" inputmode="numeric"
                           pattern="\d{6}" minlength="6" maxlength="6" autocomplete="off" required
                           placeholder="6-digit PIN" aria-label="Two-step verification PIN">
                    <button class="btn btn-sm <?= $primary ? 'btn-primary' : 'btn-outline-primary' ?>">
                        <i class="fa fa-rotate me-1"></i>Re-register the number</button>
                </form>
                <div class="wc-fix-meta">The number's two-step verification PIN. If it has none yet, the six
                    digits entered here become it, so write them down. This system does not keep it.
                    Meta allows ten registrations in 72 hours.</div>
            <?php };
        ?>
        <?php if ($authTrouble = waAuthTrouble()): ?>
        <div class="wc-state bad" style="margin-bottom:14px">
            <span class="dot"></span>
            <div>
                <b>Messages are failing because of the access token, not the display name</b>
                <span>Meta refused <?= (int)$authTrouble['n'] ?> message<?= $authTrouble['n'] === 1 ? '' : 's' ?> in the last
                    7 days, the last on <?= e(fmtDate($authTrouble['last'], 'j M Y, H:i')) ?>: the token has not been given
                    this WhatsApp account. Nothing will send until it is replaced, even once the name is approved.
                    <ol style="margin:6px 0 0;padding-left:18px">
                        <li>Meta Business Settings &rarr; Users &rarr; <b>System users</b>: pick (or add) an admin system user.</li>
                        <li><b>Assign assets</b>: the <b>WhatsApp account</b> that owns this number, with full control, and the <b>app</b>.</li>
                        <li><b>Generate new token</b> for the app, expiry <b>Never</b>, with <b>whatsapp_business_messaging</b> and
                            <b>whatsapp_business_management</b> ticked.</li>
                        <li>Paste it below under <b>Permanent access token</b> and save; then press <b>Find the business account id</b>
                            under Receiving, and submit the templates.</li>
                    </ol>
                </span>
            </div>
        </div>
        <?php endif; ?>
        <div class="wc-state <?= $snd ?>" style="margin-bottom:14px">
            <span class="dot"></span>
            <div>
                <b><?php
                    if (!$cloudNum['ok'])          echo 'Meta would not say whether this number can send';
                    elseif ($cloudNum['can_send']) echo 'This number can send messages';
                    elseif ($isPending)            echo 'Waiting on Meta to approve the display name';
                    elseif ($approved)             echo 'Meta approved the display name — one step left';
                    else                           echo 'Meta is refusing every message from this number';
                ?></b>
                <span>
                <?php if (!$cloudNum['ok']): ?>
                    <?= e($cloudNum['error']) ?>
                <?php elseif ($cloudNum['can_send']): ?>
                    Approved as <strong><?= e($cloudNum['name'] ?: 'this business') ?></strong><?php
                        if ($cloudNum['name_status'] === 'AVAILABLE_WITHOUT_REVIEW')
                            echo ' — Meta does not require a review for this name'; ?>.
                    <?php if ($cloudNum['quality'] !== '' && strtoupper($cloudNum['quality']) !== 'UNKNOWN'): ?>
                        Meta rates the number's quality
                        <strong><?= e(strtolower($cloudNum['quality'])) ?></strong>.
                    <?php endif; ?>
                <?php elseif ($isPending): ?>
                    <strong><?= e($askedName ?: $cloudNum['name'] ?: 'The name') ?></strong> is with Meta for
                    review<?php if ($askedAt !== ''): ?> since <strong><?= e(fmtDate($askedAt, 'j M Y')) ?></strong>
                    (<?= $waitDays === 0 ? 'today' : $waitDays . ' day' . ($waitDays === 1 ? '' : 's') ?>)<?php endif; ?>.
                    Meta publishes no review time; most names are decided within two working days.
                    Administrators are notified the moment Meta decides; then step 3 below finishes the job.
                <?php elseif ($approved): ?>
                    Meta approved <strong><?= e(($nameUpd['name'] ?? '') ?: $askedName) ?></strong><?= $decidedAt !== '' ? ' on ' . e($decidedAt) : '' ?>.
                    Re-register the number in step 3 below and messages start going<?= $regBy !== ''
                        ? '. Meta allows 14 days from the approval: do it by <strong>' . e($regBy) . '</strong>' : '' ?>.
                <?php else: ?>
                    Meta has no approved display name for this number<?php
                        if ($cloudNum['name'] !== ''): ?> (it shows as <strong><?= e($cloudNum['name']) ?></strong>,
                        but that is not an approval)<?php endif; ?>, so it refuses every message with
                    error <code>131037</code> &mdash; whoever it is to, whatever it says. Nothing is wrong with the
                    messages or with this system; the steps below clear it.
                    <?php if ($rejected): ?>
                        <br>Meta rejected <strong><?= e($nameUpd['name'] ?? $cloudNum['name']) ?></strong><?=
                            $rejWhy !== '' ? ': ' . e($rejWhy) : '' ?>. Submit a different name in step 1.
                    <?php endif; ?>
                <?php endif; ?>
                <?php if (!$cloudNum['can_send'] && $refused > 0): ?>
                    <br><?= $refused ?> message<?= $refused === 1 ? '' : 's' ?> refused in the last 7 days
                    <?= $refused === 1 ? 'is' : 'are' ?> kept, and can be sent in one go once this is cleared.
                <?php endif; ?>
                </span>
            </div>
        </div>

        <?php if ($cloudNum['ok'] && $slow):
            $ticket = "WhatsApp display name review pending since " . fmtDate($askedAt, 'j M Y') . "\n\n"
                    . "Business: " . getSetting('company_name', APP_NAME) . "\n"
                    . "WhatsApp number: " . ($cloudNum['display_number'] ?: '-') . "\n"
                    . "Phone number ID: " . ($cfg['phone_id'] ?? '-') . "\n"
                    . "WhatsApp Business Account ID: " . (($cfg['waba_id'] ?? '') ?: '-') . "\n"
                    . "Display name requested: " . ($askedName ?: $cloudNum['name'] ?: '-') . "\n"
                    . "Submitted: " . fmtDate($askedAt, 'j M Y') . " (" . $waitDays . " days ago, " . $waitWork . " working days); the status is still PENDING_REVIEW.\n\n"
                    . "Please complete the review of this display name, or tell us what is needed to complete it.";
        ?>
        <div class="wc-step-note wc-slow" style="margin:0 0 14px">
            <strong><i class="fa fa-hourglass-half me-1"></i>Taking longer than usual: <?= $waitWork ?> working days.</strong>
            Meta publishes no review time, and past two working days it is reasonable to ask. The best route:
            <ol>
                <li><b>Do not submit the name again.</b> A new request starts the review over and uses one of
                    Meta's ten changes in 30 days. Change it only if Meta rejects it.</li>
                <li><b>Open a ticket with Meta</b> in
                    <a href="https://business.facebook.com/direct-support/" target="_blank" rel="noopener">Direct Support</a>
                    (Meta answers within 24 hours on business days), or through
                    <a href="https://developers.facebook.com/support/" target="_blank" rel="noopener">Meta developer support</a>,
                    and paste the details below.</li>
                <li><b>While you wait, check two things Meta looks at:</b> that the business portfolio is verified
                    (Business Settings &rarr; Security Center), and that <strong><?= e($askedName ?: $cloudNum['name'] ?: 'the name') ?></strong>
                    is how the business appears on its website, signage and Google.</li>
            </ol>
            <textarea class="form-control form-control-sm wc-ticket" id="waTicket" rows="8" readonly><?= e($ticket) ?></textarea>
            <button type="button" class="btn btn-sm btn-outline-primary mt-2" id="waTicketCopy"
                    onclick="(function(b){var t=document.getElementById('waTicket');t.select();(navigator.clipboard?navigator.clipboard.writeText(t.value):Promise.reject()).catch(function(){document.execCommand('copy');}).finally(function(){b.innerHTML='<i class=&quot;fa fa-check me-1&quot;></i>Copied';});})(this)">
                <i class="fa fa-copy me-1"></i>Copy the details</button>
        </div>
        <?php endif; ?>

        <?php if ($cloudNum['ok'] && !$cloudNum['can_send']): ?>
        <div class="wc-fix">
            <div class="wc-fix-step <?= ($isPending || $approved) ? 'done' : 'now' ?>">
                <span class="n"><?= ($isPending || $approved) ? '<i class="fa fa-check"></i>' : '1' ?></span>
                <div class="b">
                    <b>Ask Meta to approve the display name</b>
                    <p>The name customers see at the top of the chat. It has to match the business as the
                        public knows it (signage, website, Google) with no slogans, web addresses or words
                        like "official". Meta allows ten changes in 30 days.</p>
                    <?php $nameForm($suggest); ?>
                    <?php if ($askedName !== '' && ($isPending || $approved)): ?>
                    <div class="wc-fix-meta">Asked for: <strong><?= e($askedName) ?></strong>.</div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="wc-fix-step <?= $approved ? 'done' : ($isPending ? 'now' : '') ?>">
                <span class="n"><?= $approved ? '<i class="fa fa-check"></i>' : '2' ?></span>
                <div class="b">
                    <b>Wait for Meta's decision</b>
                    <p><?php if ($isPending): ?>In review now<?= $askedAt !== '' ? ', since ' . e(fmtDate($askedAt, 'j M')) : '' ?>. Meta publishes no review time; most names are decided within two working days.
                       <?php elseif ($approved): ?>Approved<?= $decidedAt !== '' ? ' on ' . e($decidedAt) : '' ?>.
                       <?php elseif ($rejected): ?>Rejected<?= $rejWhy !== '' ? ': ' . e($rejWhy) : '' ?>. Submit a different name in step 1.
                       <?php else: ?>Most names are decided within two working days.<?php endif; ?>
                       Administrators get a notification the moment Meta decides, and this page reads the
                       state from Meta every time it opens.</p>
                </div>
            </div>
            <div class="wc-fix-step <?= $approved ? 'now' : '' ?>">
                <span class="n">3</span>
                <div class="b">
                    <b>Re-register the number</b>
                    <p>Meta switches an approved name on only when the number is registered again. This is
                        the step that is easy to miss: doing it before the approval has no effect, and Meta allows
                        14 days from the approval<?= $regBy !== '' ? ' (until <strong>' . e($regBy) . '</strong>)' : '' ?>.</p>
                    <?php $registerForm($approved); ?>
                </div>
            </div>
        </div>
        <div class="wc-fix-meta" style="margin-top:10px">
            Prefer Meta's own screens? The same is in
            <a href="https://business.facebook.com/wa/manage/phone-numbers/" target="_blank" rel="noopener">WhatsApp Manager</a>
            &rarr; Phone numbers &rarr; Settings &rarr; Profile.
        </div>
        <?php endif; ?>

        <?php if ($cloudNum['ok'] && $cloudNum['can_send']): ?>
        <?php if ($refused > 0): ?>
        <form method="post" class="wc-inline" style="margin-bottom:12px">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="cloud_retry">
            <button class="btn btn-sm btn-primary"><i class="fa fa-paper-plane me-1"></i>Send the
                <?= $refused ?> refused message<?= $refused === 1 ? '' : 's' ?> again</button>
            <span style="font-size:12px;color:var(--text-2)">Messages Meta refused in the last 7 days
                (while the name was waiting, for example). Older ones are left alone.</span>
        </form>
        <?php endif; ?>
        <?php /* The second limit on sending, and the one that surprises people who
                 have just got past the first. Stated here while it is cheap to
                 read, not at the moment a reply bounces. */ ?>
        <div class="wc-step-note" style="margin-top:0">
            <strong>One rule still applies to every message.</strong>
            The official API carries a freely-typed message only to somebody who has
            written in the <strong>last 24 hours</strong>. Outside that window it takes
            only a message template Meta approved in advance — so a reply in a live
            conversation always goes, while an unprompted first approach needs a
            template. Replies from the
            <a href="<?= BASE_URL ?>/modules/whatsapp/index.php">inbox</a> are almost
            always inside the window.
        </div>
        <details class="wc-more">
            <summary>Display name and registration</summary>
            <p class="wc-fix-meta">To change the display name, submit the new one; it goes to Meta for
                review and the current one stays until it is approved.</p>
            <?php $nameForm($cloudNum['name']); ?>
            <p class="wc-fix-meta" style="margin-top:12px">If messages are still refused with error
                <code>131037</code> although the name shows as approved, register the number again.</p>
            <?php $registerForm(false); ?>
        </details>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>
<?php if ($provider === 'cloud' && waConfigured()):
    require_once __DIR__ . '/_meta_templates.php';
    $mtCat = waMetaCatalog();
    $mtSt  = waMetaStatuses($db);
    $mtOn  = getSetting('wa_meta_templates_on', '1') === '1';
    $mtChip = static function (?array $row): string {
        $st = strtoupper((string)($row['status'] ?? 'NOT_SUBMITTED'));
        [$lbl, $bg, $fg] = match ($st) {
            'APPROVED'               => ['Approved', '#dcfce7', '#166534'],
            'PENDING', 'IN_APPEAL'   => ['In review at Meta', '#fef3c7', '#92400e'],
            'REJECTED'               => ['Rejected', '#fee2e2', '#991b1b'],
            'PAUSED', 'DISABLED'     => [ucfirst(strtolower($st)) . ' by Meta', '#fee2e2', '#991b1b'],
            default                  => ['Not submitted', '#f1f5f9', '#475569'],
        };
        return '<span style="display:inline-block;padding:3px 10px;border-radius:999px;font-size:11.5px;font-weight:700;background:' . $bg . ';color:' . $fg . '">' . e($lbl) . '</span>';
    };
    $mtApproved = count(array_filter($mtSt, static fn($r) => strtoupper((string)$r['status']) === 'APPROVED'));
?>
<div class="wc-card" id="templates">
    <header>
        <h2><i class="fa fa-file-lines" style="color:#7c3aed"></i>Message templates</h2>
        <span style="font-size:11.5px;color:var(--text-3)"><?= $mtApproved ?> of <?= count($mtCat) ?> approved</span>
    </header>
    <div class="wc-body">
        <p class="wc-fix-meta" style="margin-top:0">Meta delivers a free message only to a customer who has written to you in the last 24 hours.
            Everyone else, which is most automatic messages (invoices, payments, reminders, follow-ups), can only be sent an
            <b>approved template</b>. Submit these once; when Meta approves them, the system uses the right one by itself for anyone outside the window.
            Messages inside the window still go exactly as written.</p>
        <div class="table-responsive">
        <table class="table table-sm align-middle mb-2" style="font-size:13px">
            <thead><tr><th>Template</th><th>Used for</th><th>Category</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($mtCat as $tk => $t): $row = $mtSt[$tk] ?? null; $st = strtoupper((string)($row['status'] ?? '')); ?>
            <tr>
                <td><b><?= e($t['label']) ?></b><div style="font-size:11.5px;color:var(--text-3)"><code><?= e($t['name']) ?></code></div>
                    <details style="font-size:12px;margin-top:4px"><summary style="cursor:pointer;color:var(--text-3)">Wording</summary>
                        <div style="white-space:pre-line;background:#f0fdf4;border:1px solid #bbf7d0;border-radius:10px;padding:8px 10px;margin-top:6px;max-width:440px"><?= e($t['body']) ?></div></details></td>
                <td style="font-size:12px;color:var(--text-2);max-width:260px"><?= e($t['use']) ?></td>
                <td><?= e(ucfirst(strtolower($t['category']))) ?></td>
                <td><?= $mtChip($row) ?><?php if (!empty($row['reason'])): ?><div style="font-size:11.5px;color:#991b1b;margin-top:3px"><?= e(str_replace('_', ' ', strtolower((string)$row['reason']))) ?></div><?php endif; ?></td>
                <td class="text-end">
                    <?php if (!$row || $st === 'NOT_SUBMITTED' || $st === ''): ?>
                    <form method="POST" class="d-inline"><?= csrfField() ?><input type="hidden" name="action" value="meta_tpl_submit"><input type="hidden" name="tkey" value="<?= e($tk) ?>">
                        <button class="btn btn-sm btn-outline-success"><i class="fa fa-paper-plane me-1"></i>Submit</button></form>
                    <?php elseif ($st === 'REJECTED'): ?>
                    <a href="https://business.facebook.com/wa/manage/message-templates/" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary">Edit in WhatsApp Manager</a>
                    <?php endif; ?>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <div class="d-flex gap-2 flex-wrap align-items-center">
            <?php if (count($mtSt) < count($mtCat)): ?>
            <form method="POST"><?= csrfField() ?><input type="hidden" name="action" value="meta_tpl_submit"><input type="hidden" name="tkey" value="all">
                <button class="btn btn-sm btn-success"><i class="fa fa-paper-plane me-1"></i>Submit all to Meta</button></form>
            <?php endif; ?>
            <form method="POST"><?= csrfField() ?><input type="hidden" name="action" value="meta_tpl_sync">
                <button class="btn btn-sm btn-outline-secondary"><i class="fa fa-rotate me-1"></i>Refresh statuses</button></form>
            <form method="POST" class="ms-auto d-flex align-items-center gap-2"><?= csrfField() ?><input type="hidden" name="action" value="meta_tpl_toggle">
                <div class="form-check form-switch m-0"><input class="form-check-input" type="checkbox" name="on" value="1" id="mtOn" <?= $mtOn ? 'checked' : '' ?> onchange="this.form.submit()">
                    <label class="form-check-label small" for="mtOn">Use templates for customers outside the 24-hour window</label></div></form>
        </div>
    </div>
</div>
<?php endif; ?>

<?php /* The official API needs two values that do not come from Meta: they come
         from here. Nothing on screen used to show them, which left the callback
         impossible to fill in without guessing. Shown only for the official API,
         so the existing connection's page is unchanged. */ ?>
<div class="wc-card" id="paneCloudSetup" style="<?= $provider === 'cloud' ? '' : 'display:none' ?>">
    <header><h2><i class="fa fa-plug-circle-check" style="color:#25d366"></i>Connecting this to Meta</h2></header>
    <div class="wc-body">

        <div class="wc-step-note">
            <strong>These two are produced here, not in Meta.</strong>
            Meta's <em>Configure Webhooks</em> box asks for a callback address and a
            verify token. Copy them from this panel and paste them there &mdash; there
            is nothing to look up and nothing to invent.
        </div>

        <div style="margin-top:16px">
            <label class="wc-copy-label">1. Callback URL</label>
            <div class="wc-hook">
                <code id="waCbUrl"><?= e($webhookUrl) ?></code>
                <button type="button" class="btn btn-sm btn-outline-secondary"
                        onclick="waCopy(this,'waCbUrl')"><i class="fa fa-copy me-1"></i>Copy</button>
            </div>
            <div class="hint">Paste it whole. The <code>?k=</code> on the end is what proves a
                caller really is Meta; without it the messages that arrive later are refused.</div>
        </div>

        <div style="margin-top:14px">
            <label class="wc-copy-label">2. Verify token</label>
            <div class="wc-hook">
                <code id="waCbTok"><?= e($hookSecret) ?></code>
                <button type="button" class="btn btn-sm btn-outline-secondary"
                        onclick="waCopy(this,'waCbTok')"><i class="fa fa-copy me-1"></i>Copy</button>
            </div>
            <div class="hint">Meta sends this back once to prove the address belongs to you.
                It is the same secret as the one in the address above, so there is only ever
                one thing to keep safe.</div>
        </div>

        <div class="wc-verify <?= $cloudVerifiedAt !== '' ? 'ok' : 'wait' ?>" style="margin-top:14px">
            <i class="fa <?= $cloudVerifiedAt !== '' ? 'fa-circle-check' : 'fa-circle-half-stroke' ?>"></i>
            <span>
            <?php if ($cloudVerifiedAt !== ''): ?>
                Meta verified this callback on <strong><?= e(date('j M Y, H:i', strtotime($cloudVerifiedAt))) ?></strong>.
                <?= $waCalledAt !== ''
                        ? 'It last called on ' . e(date('j M Y, H:i', strtotime($waCalledAt))) . '.'
                        : 'It has not called since.' ?>
            <?php else: ?>
                Meta has not called this address yet. Press <strong>Verify and save</strong> in the
                app dashboard &mdash; this line changes by itself once it goes through.
            <?php endif; ?>
            </span>
        </div>

        <h3 class="wc-h3">Then, in the Meta app dashboard</h3>
        <ol class="wc-steps">
            <li><strong>WhatsApp &rarr; Configuration &rarr; Webhooks &rarr; Edit.</strong>
                Paste the two values above and press <em>Verify and save</em>.</li>
            <li><strong>Still on Configuration, press <em>Manage</em> and tick
                <code>messages</code>.</strong> This is the step that is usually missed:
                a verified callback that is not subscribed to anything is called for
                nothing, which looks connected and behaves exactly like broken. The
                <a href="#receiving">Receiving</a> panel above reads this back from Meta
                and will subscribe the app for you.</li>
            <li><strong>Publish the app.</strong> While it is unpublished Meta delivers
                only test messages sent from the dashboard &mdash; no real customer
                message reaches here, including from your own staff.</li>
        </ol>

        <h3 class="wc-h3">Where the three credentials above come from</h3>
        <ol class="wc-steps">
            <li><strong>Phone number ID</strong> &mdash; WhatsApp &rarr; API setup, under
                <em>From</em>. It is the long number beneath the phone number, not the
                phone number itself.</li>
            <li><strong>Business account ID</strong> &mdash; on that same API setup page,
                labelled <em>WhatsApp Business Account ID</em>. It is what lets the
                <a href="#receiving">Receiving</a> panel read back whether Meta is actually
                delivering, so it is worth having even though sending works without it.</li>
            <li><strong>Permanent access token</strong> &mdash; Business settings &rarr;
                Users &rarr; <em>System users</em>. Add a system user, give it the
                WhatsApp account under <em>Add assets</em>, then <em>Generate new token</em>
                against this app with <code>whatsapp_business_messaging</code> and
                <code>whatsapp_business_management</code> ticked. The token on the API
                setup page expires after 24 hours and will stop the system overnight.</li>
        </ol>
        <div class="hint" style="margin-top:10px">
            The number has to be one Meta can take over. If it is signed in to the
            ordinary WhatsApp app anywhere, delete that account first, or Meta will
            refuse to verify it.
        </div>

        <a href="https://developers.facebook.com/apps/" target="_blank" rel="noopener"
           class="btn btn-sm btn-outline-secondary" style="margin-top:14px">
            <i class="fa fa-arrow-up-right-from-square me-1"></i>Open the Meta app dashboard</a>
    </div>
</div>
<form method="post">
    <?= csrfField() ?>
    <input type="hidden" name="action" value="save">
    <div class="wc-card">
        <header><h2><i class="fa fa-sliders" style="color:#2563eb"></i>How this system reaches WhatsApp</h2></header>
        <div class="wc-body">
            <div class="wc-pick">
                <label class="wc-opt <?= $provider === 'green' ? 'on' : '' ?>" id="optGreen">
                    <input type="radio" name="provider" value="green" <?= $provider === 'green' ? 'checked' : '' ?>>
                    <b>Scan a QR code</b>
                    <span>Uses the number the showroom already has, with its existing chats.
                          Live the moment it is scanned. Not sanctioned by Meta, so the
                          number carries some risk, and the bridge is a paid service.</span>
                </label>
                <label class="wc-opt <?= $provider === 'cloud' ? 'on' : '' ?>" id="optCloud">
                    <input type="radio" name="provider" value="cloud" <?= $provider === 'cloud' ? 'checked' : '' ?>>
                    <b>Official Meta API</b>
                    <span>A number verified with Meta. No ban risk and real delivery
                          receipts, but it cannot also be used in the WhatsApp app, and a
                          conversation can only be opened with an approved template.</span>
                </label>
            </div>

            <div id="paneGreen" style="<?= $provider === 'green' ? '' : 'display:none' ?>">
                <div class="row g-3">
                    <div class="col-md-4 wc-field">
                        <label>Instance ID</label>
                        <input type="text" name="green_instance" class="form-control"
                               value="<?= e($cfg['instance'] ?? '') ?>" placeholder="e.g. 1101234567">
                        <div class="hint">From the bridge provider's console.</div>
                    </div>
                    <div class="col-md-4 wc-field">
                        <label>API token</label>
                        <input type="password" name="green_token" class="form-control" autocomplete="new-password"
                               placeholder="<?= ($cfg['token'] ?? '') !== '' ? 'Saved — leave blank to keep it' : 'Paste the token' ?>">
                        <div class="hint">Never shown again once saved. Leave blank to keep the current one.</div>
                    </div>
                    <div class="col-md-4 wc-field">
                        <label>API host</label>
                        <input type="text" name="green_host" class="form-control"
                               value="<?= e($cfg['host'] ?? 'https://api.greenapi.com') ?>">
                        <div class="hint">Change only if your provider gave you a different address.</div>
                    </div>
                </div>
            </div>

            <div id="paneCloud" style="<?= $provider === 'cloud' ? '' : 'display:none' ?>">
                <div class="row g-3">
                    <div class="col-md-4 wc-field">
                        <label>Phone number ID</label>
                        <input type="text" name="cloud_phone_id" class="form-control"
                               value="<?= e($cfg['phone_id'] ?? '') ?>">
                        <div class="hint">Meta → WhatsApp → API setup, under <em>From</em> — the long number <em>beneath</em> the phone number.</div>
                    </div>
                    <div class="col-md-4 wc-field">
                        <label>Permanent access token</label>
                        <input type="password" name="cloud_token" class="form-control" autocomplete="new-password"
                               placeholder="<?= ($cfg['token'] ?? '') !== '' ? 'Saved — leave blank to keep it' : 'Paste the token' ?>">
                        <div class="hint">A <em>system user</em> token from Business settings. The one on the API setup page expires in 24 hours and stops the system overnight.</div>
                    </div>
                    <div class="col-md-4 wc-field">
                        <label>Business account ID</label>
                        <input type="text" name="cloud_waba_id" class="form-control"
                               value="<?= e($cfg['waba_id'] ?? '') ?>">
                        <div class="hint">On the same API setup page, as <em>WhatsApp Business Account ID</em>.
                            Fill this in: without it the system cannot tell whether Meta is set to
                            deliver anything, and cannot switch it on for you.</div>
                    </div>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-md-4 wc-field">
                    <label>Country dialling code</label>
                    <input type="text" name="country_code" class="form-control"
                           value="<?= e(waCountryCode()) ?>" maxlength="4"
                           inputmode="numeric" placeholder="254">
                    <div class="hint">Just the country — <strong>254</strong> for Kenya.
                        Not the company's phone number: this is what turns 0712… into
                        254712… so a message can be addressed.</div>
                </div>
            </div>

            <button class="btn btn-primary"><i class="fa fa-floppy-disk me-1"></i>Save connection</button>
        </div>
    </div>
</form>

<div class="wc-card" id="autoreply">
    <header>
        <h2><i class="fa fa-robot" style="color:#0891b2"></i>Karl answers when nobody can</h2>
        <?php $ac = waAutoConfig(); ?>
        <span style="font-size:11.5px;color:<?= $ac['enabled'] ? '#15803d' : 'var(--text-3)' ?>">
            <?= $ac['enabled'] ? 'On' : 'Off' ?>
            <?php if ($ac['enabled']): ?>
                · <?= waWithinHours($db, $ac) ? 'the showroom is open now' : 'the showroom is closed now' ?>
            <?php endif; ?>
        </span>
    </header>
    <div class="wc-body">
        <p class="small" style="color:var(--text-2);margin-bottom:14px">
            A customer who writes at ten at night currently hears nothing until morning.
            With this on, Karl acknowledges them, answers the few things that are safely
            factual, and says a colleague will follow up — and signs the message so nobody
            is misled about who they are talking to.
        </p>
        <div class="alert alert-warning py-2 small" style="margin-bottom:14px">
            <strong>What Karl will never do:</strong> quote or negotiate a price, say whether a
            particular vehicle is available, promise a date or a callback, accept an offer, or
            invent anything about a car. If a customer asks any of that, he says a colleague
            will confirm it. He answers every message while nobody else is, and stops the
            moment a colleague replies — for the next
            <?= (int)$ac['handover'] ?> minute<?= $ac['handover'] === 1 ? '' : 's' ?>,
            after which an unanswered customer is picked up again rather than left.
        </div>

        <form method="post">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="auto">

            <div class="wc-field">
                <label style="display:flex;align-items:center;gap:9px;cursor:pointer">
                    <input type="checkbox" name="enabled" value="1" <?= $ac['enabled'] ? 'checked' : '' ?>>
                    <span>Let Karl reply to customers nobody has answered</span>
                </label>
            </div>

            <div class="row g-3">
                <div class="col-md-3 wc-field">
                    <label>Open at</label>
                    <input type="time" name="open" class="form-control" value="<?= e($ac['open']) ?>">
                </div>
                <div class="col-md-3 wc-field">
                    <label>Close at</label>
                    <input type="time" name="close" class="form-control" value="<?= e($ac['close']) ?>">
                    <div class="hint">Outside these hours Karl replies straight away.</div>
                </div>
                <div class="col-md-6 wc-field">
                    <label>Open on</label>
                    <div style="display:flex;gap:10px;flex-wrap:wrap;padding-top:5px">
                        <?php
                        $set = array_map('intval', explode(',', $ac['days']));
                        foreach ([1=>'Mon',2=>'Tue',3=>'Wed',4=>'Thu',5=>'Fri',6=>'Sat',7=>'Sun'] as $i => $lbl): ?>
                        <label style="font-size:12.5px;display:flex;align-items:center;gap:4px;cursor:pointer">
                            <input type="checkbox" name="days[]" value="<?= $i ?>"
                                   <?= in_array($i, $set, true) ? 'checked' : '' ?>><?= $lbl ?>
                        </label>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-md-4 wc-field">
                    <label>Give the team this long first</label>
                    <input type="number" name="grace" class="form-control" min="1" max="180"
                           value="<?= (int)$ac['grace'] ?>">
                    <div class="hint">Minutes, during opening hours. A real person always gets
                        first refusal on a live customer.</div>
                </div>
                <div class="col-md-4 wc-field">
                    <label>A colleague holds the thread for</label>
                    <input type="number" name="handover" class="form-control" min="5" max="1440"
                           value="<?= (int)$ac['handover'] ?>">
                    <div class="hint">Minutes. Once anyone here replies, Karl says nothing for
                        this long — then picks up a customer still being ignored.</div>
                </div>
                <div class="col-md-4 wc-field">
                    <label>Least gap between replies</label>
                    <input type="number" name="gap" class="form-control" min="5" max="600"
                           value="<?= (int)$ac['gap'] ?>">
                    <div class="hint">Seconds, so three lines typed in a row get one answer.
                        Not a limit on how often a customer may be answered.</div>
                </div>
            </div>

            <div class="row g-3">
                <div class="col-md-4 wc-field">
                    <label>Most replies to one person a day</label>
                    <input type="number" name="daily" class="form-control" min="5" max="200"
                           value="<?= (int)$ac['daily'] ?>">
                    <div class="hint">A stop against an auto-responder on the other end, not
                        against a real conversation — no customer will reach it.</div>
                </div>
            </div>

            <div class="wc-field">
                <label>How Karl signs off</label>
                <input type="text" name="signature" class="form-control" maxlength="160"
                       value="<?= e($ac['signature']) ?>"
                       placeholder="— Karl, automated assistant. A colleague will follow up personally.">
                <div class="hint">Left blank, that sentence is used. A customer is entitled to know
                    they are not talking to a person.</div>
            </div>

            <button class="btn btn-primary"><i class="fa fa-floppy-disk me-1"></i>Save</button>
        </form>

        <div style="margin-top:16px;padding-top:14px;border-top:1px solid var(--border);
                    font-size:12px;color:var(--text-3)">
            Out of hours Karl answers the moment a message arrives. During opening hours the
            grace period has to expire with nobody having replied, and nothing tells the server
            that a period of silence has ended — so that case needs a scheduled sweep:
            <code style="font-size:11.5px">*/5 * * * * php <?= e(BASE_PATH) ?>/modules/whatsapp/cron_auto.php</code>
        </div>
    </div>
</div>

<div class="wc-card" id="history">
    <header>
        <h2><i class="fa fa-clock-rotate-left" style="color:#7c3aed"></i>Existing conversations</h2>
        <span style="font-size:11.5px;color:var(--text-3)">
            <?php
            $haveMsgs = 0; $haveConvs = 0;
            try {
                $haveMsgs  = (int)$db->query("SELECT COUNT(*) FROM wa_messages")->fetchColumn();
                $haveConvs = (int)$db->query("SELECT COUNT(*) FROM wa_conversations
                                               WHERE last_message_at IS NOT NULL")->fetchColumn();
            } catch (\Throwable $_) {}
            echo (int)$haveConvs . ' thread(s), ' . (int)$haveMsgs . ' message(s) in the inbox';
            ?></span>
    </header>
    <div class="wc-body">
        <p class="small" style="color:var(--text-2);margin-bottom:12px">
            The showroom did not start using WhatsApp the day this system was connected.
            This pulls the conversations already on the linked phone into the inbox —
            both sides of each thread, dated as they happened, and marked read, because
            they have been. It can be run again at any time: nothing is ever added twice,
            and it carries on where it left off.
        </p>

        <?php if (waProvider() === 'cloud'): ?>
        <div class="alert alert-secondary py-2 small mb-0">
            The official Meta API does not hand over past conversations — it only delivers
            messages sent after the number was connected.
        </div>
        <?php elseif (!waConfigured()): ?>
        <div class="alert alert-secondary py-2 small mb-0">Connect WhatsApp first.</div>
        <?php else: ?>
        <div class="d-flex gap-2 align-items-center flex-wrap">
            <button class="btn btn-primary btn-sm" id="waImportBtn">
                <i class="fa fa-download me-1"></i>Import existing conversations</button>
            <label class="small" style="color:var(--text-2)">
                messages per chat
                <select id="waPerChat" class="form-select form-select-sm d-inline-block"
                        style="width:auto;margin-left:4px">
                    <option value="50">50</option>
                    <option value="100" selected>100</option>
                    <option value="300">300</option>
                    <option value="1000">everything</option>
                </select>
            </label>
        </div>
        <div id="waImportBox" style="display:none;margin-top:14px">
            <div style="height:7px;background:var(--surface-alt);border-radius:4px;overflow:hidden">
                <div id="waImportBar" style="height:100%;width:0;background:#16a34a;
                     border-radius:4px;transition:width .3s"></div>
            </div>
            <div id="waImportMsg" style="font-size:12.5px;color:var(--text-2);margin-top:7px"></div>
            <div id="waImportLog" style="font-size:11.5px;color:var(--text-3);margin-top:5px;
                 max-height:130px;overflow-y:auto"></div>
        </div>
        <?php endif; ?>
    </div>
</div>

<div class="wc-card" id="replies">
    <header>
        <h2><i class="fa fa-bolt" style="color:#d97706"></i>Quick replies</h2>
        <span style="font-size:11.5px;color:var(--text-3)">
            <?= count($templates) ?> saved · {name} {company} {agent} {phone} are filled in automatically</span>
    </header>
    <div class="wc-body">
        <form method="post" class="row g-2 align-items-end mb-3">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="template">
            <div class="col-md-3">
                <label class="form-label small fw-semibold mb-1">Name</label>
                <input type="text" name="title" class="form-control form-control-sm" maxlength="80"
                       placeholder="e.g. Directions" required>
            </div>
            <div class="col-md-7">
                <label class="form-label small fw-semibold mb-1">Message</label>
                <input type="text" name="body" class="form-control form-control-sm"
                       placeholder="Hi {name}, we are on Mombasa Road opposite…" required>
            </div>
            <div class="col-md-2">
                <button class="btn btn-sm btn-primary w-100"><i class="fa fa-plus me-1"></i>Add</button>
            </div>
        </form>

        <?php if (!$templates): ?>
            <div style="color:var(--text-3);font-size:13px;text-align:center;padding:14px">
                No quick replies yet. The six sentences the showroom sends every day belong here.
            </div>
        <?php else: foreach ($templates as $t): ?>
        <div class="wc-tpl">
            <div class="wc-tpl-b">
                <b><?= e($t['title']) ?></b>
                <p><?= e($t['body']) ?></p>
            </div>
            <form method="post" onsubmit="return confirm('Remove this quick reply?')">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="template_delete">
                <input type="hidden" name="template_id" value="<?= (int)$t['id'] ?>">
                <button class="btn btn-sm btn-outline-danger"><i class="fa fa-trash"></i></button>
            </form>
        </div>
        <?php endforeach; endif; ?>
    </div>
</div>

<script>
var WA_BASE = '<?= BASE_URL ?>';
var WA_CSRF = '<?= csrfToken() ?>';
(function () {
    // Provider panes
    var g = document.getElementById('optGreen'), c = document.getElementById('optCloud');
    function sync() {
        var green = document.querySelector('input[name=provider][value=green]').checked;
        document.getElementById('paneGreen').style.display = green ? '' : 'none';
        document.getElementById('paneCloud').style.display = green ? 'none' : '';
        // The Meta panel belongs to the same choice, so it appears the moment
        // the official API is picked rather than only after a save.
        var cs = document.getElementById('paneCloudSetup');
        if (cs) cs.style.display = green ? 'none' : '';
        g.classList.toggle('on', green); c.classList.toggle('on', !green);
    }
    [g, c].forEach(function (el) { el && el.addEventListener('change', sync); });

    // Copy any of the boxes on the page. waCopyHook below is the older,
    // single-purpose version and is left alone: it is wired to a button in
    // the panel above this one.
    window.waCopy = function (btn, id) {
        var el = document.getElementById(id);
        if (!el) return;
        navigator.clipboard.writeText(el.textContent.trim()).then(function () {
            var o = btn.innerHTML;
            btn.innerHTML = '<i class="fa fa-check me-1"></i>Copied';
            setTimeout(function () { btn.innerHTML = o; }, 1600);
        });
    };

    window.waCopyHook = function (btn) {
        var t = document.getElementById('waHook').textContent.trim();
        navigator.clipboard.writeText(t).then(function () {
            var o = btn.innerHTML;
            btn.innerHTML = '<i class="fa fa-check me-1"></i>Copied';
            setTimeout(function () { btn.innerHTML = o; }, 1600);
        });
    };

    // The QR rotates every few seconds, so the page follows it rather than
    // making somebody reload and wonder why the camera will not catch it.
    var box = document.getElementById('waQrBox');
    if (!box) return;
    var stop = false;

    // What the page was rendered with. A page that ARRIVES connected has
    // nothing to wait for and nothing to reveal; only a scan that happens
    // while somebody is watching is worth reacting to.
    var linkedOnArrival = <?= $status['state'] === 'connected' ? 'true' : 'false' ?>;

    function paint(s) {
        var band  = document.getElementById('waState');
        var label = document.getElementById('waStateLabel');
        var det   = document.getElementById('waStateDetail');
        if (band) {
            band.className = 'wc-state ' + (s.state === 'connected' ? 'ok'
                          : (s.state === 'scan' || s.state === 'starting') ? 'wait' : 'bad');
        }
        if (label) label.textContent = s.label + (s.phone ? ' — ' + s.phone : '');
        if (det)   det.textContent   = s.detail || '';

        if (s.state === 'connected') {
            box.innerHTML = '<div class="ph"><i class="fa fa-circle-check" style="font-size:30px;color:#16a34a"></i>'
                          + '<div style="margin-top:10px">Linked. The team can send.</div></div>';
            stop = true;
            // Reload ONLY when the scan happened while this page was open, to
            // bring in the unlink button. Reloading whenever the state reads
            // 'connected' turned an already-linked page into an endless reload
            // — the page visibly blinked, and each cycle spent another handful
            // of provider calls, which is what was drawing the rate limit that
            // made the receiving panel report a fault that did not exist.
            if (!linkedOnArrival) setTimeout(function () { location.reload(); }, 1200);
            return;
        }
        if (s.qr) {
            box.innerHTML = '<img alt="WhatsApp linking code" src="data:image/png;base64,' + s.qr + '">';
        } else if (!box.querySelector('img')) {
            box.innerHTML = '<div class="ph"><i class="fa fa-spinner fa-spin" style="font-size:22px"></i>'
                          + '<div style="margin-top:10px">' + (s.detail || 'Waiting…') + '</div></div>';
        }
    }

    function tick() {
        if (stop) return;
        fetch('<?= BASE_URL ?>/modules/whatsapp/api/status.php' + (linkedOnArrival ? '' : '?qr=1'),
              { credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (d) { if (d && d.ok) paint(d); })
            .catch(function () { /* a dropped poll is not worth a message */ })
            // Six seconds while waiting for a scan, because the code rotates
            // that fast. Once linked there is nothing to catch but a dropout,
            // and every poll costs a provider call.
            .finally(function () { if (!stop) setTimeout(tick, linkedOnArrival ? 60000 : 6000); });
    }
    tick();

    // ── pulling in what is already on the phone ──
    //
    // Three chats a request. A shared host cuts off a long request without
    // saying so, and a job that dies silently half way through is worse than
    // one that never started, because nothing tells you which half is missing.
    var impBtn = document.getElementById('waImportBtn');
    if (impBtn) {
        impBtn.addEventListener('click', function () {
            var box = document.getElementById('waImportBox'),
                bar = document.getElementById('waImportBar'),
                msg = document.getElementById('waImportMsg'),
                log = document.getElementById('waImportLog'),
                per = document.getElementById('waPerChat').value;
            box.style.display = '';
            impBtn.disabled  = true;
            impBtn.innerHTML = '<i class="fa fa-spinner fa-spin me-1"></i>Importing…';
            var brought = 0, fromThem = 0, fromUs = 0, offered = 0;

            function fail(text) {
                msg.innerHTML = '<span style="color:#b91c1c">' + text + '</span>';
                impBtn.disabled  = false;
                impBtn.innerHTML = '<i class="fa fa-rotate-right me-1"></i>Try again';
            }

            function step(offset) {
                var fd = new FormData();
                fd.append('csrf_token', WA_CSRF);
                fd.append('offset', offset);
                fd.append('per_chat', per);
                fd.append('batch', 3);
                fetch(WA_BASE + '/modules/whatsapp/api/import.php',
                      { method: 'POST', body: fd, credentials: 'same-origin' })
                    .then(function (r) { return r.json(); })
                    .then(function (d) {
                        if (!d || !d.ok) { fail((d && d.error) || 'The import stopped.'); return; }
                        brought  += d.messages   || 0;
                        fromThem += d.from_them  || 0;
                        fromUs   += d.from_us    || 0;
                        offered  += d.offered    || 0;
                        bar.style.width = (d.total ? Math.round((d.next / d.total) * 100) : 100) + '%';
                        msg.textContent = d.next + ' of ' + d.total + ' chats · ' + brought
                                        + ' message' + (brought === 1 ? '' : 's') + ' brought in';
                        (d.chats || []).forEach(function (c) {
                            if (!c.messages) return;
                            var line = document.createElement('div');
                            // Both directions per chat, so a chat that came back
                            // one-sided is visible while it happens rather than
                            // only noticed later in the inbox.
                            line.textContent = c.name + ' — ' + c.messages
                                             + ' (' + (c.in || 0) + ' from them, '
                                             + (c.out || 0) + ' from us)';
                            log.insertBefore(line, log.firstChild);
                        });
                        if (d.finished) {
                            var summary = '<span style="color:#15803d">Done. ' + brought
                                        + ' message' + (brought === 1 ? '' : 's') + ' from '
                                        + d.total + ' chats are now in the inbox — '
                                        + fromThem + ' from customers, ' + fromUs + ' from us.</span>';
                            // The case that brought this about: the provider handed
                            // over plenty and none of it was inbound. That is its
                            // journal, not this import, and saying so saves somebody
                            // running it four more times expecting a different answer.
                            if (offered > 0 && fromThem === 0) {
                                summary += '<div style="color:#b45309;margin-top:8px;font-size:12px">'
                                  + 'Every message the provider handed over was one of ours. '
                                  + 'WhatsApp history lives on the provider\'s side, and it only '
                                  + 'keeps what it was recording at the time — if incoming messages '
                                  + 'were switched off, or the chats are older than it retains, they '
                                  + 'are not there to fetch. Everything customers send from now on '
                                  + 'arrives normally.</div>';
                            }
                            msg.innerHTML = summary;
                            impBtn.disabled  = false;
                            impBtn.innerHTML = '<i class="fa fa-rotate-right me-1"></i>Run again';
                            return;
                        }
                        step(d.next);
                    })
                    .catch(function () {
                        fail('The connection dropped. Run it again — it carries on where it left off.');
                    });
            }
            step(0);
        });
    }
}());
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
