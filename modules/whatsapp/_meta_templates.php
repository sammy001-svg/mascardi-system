<?php
/**
 * WhatsApp message templates, for the official Meta API.
 *
 * Meta lets a business write freely to a customer only within 24 hours of the
 * customer's last message. Outside that window it delivers nothing but a
 * template approved in advance (error 131047 otherwise). Most of what this
 * system sends on its own (an invoice, a payment, a reminder, a follow-up) goes
 * to somebody who has not written that day, so without templates those
 * messages are refused.
 *
 * Three templates cover every automatic message, each wrapping the system's own
 * text in a fixed greeting and sign-off:
 *
 *   account_update    reservations, payments, invoices, quotations, bookings,
 *                     deliveries, statements, messages from the team (UTILITY)
 *   payment_reminder  balance reminders, invoices due and overdue (UTILITY)
 *   lead_followup     follow-ups to enquiries and leads (MARKETING)
 *
 * They are submitted to Meta from WhatsApp › Connection › Message templates,
 * and their approval is tracked there (wa_meta_templates). sendWhatsApp() then
 * uses the right one by itself whenever the customer is outside the window; a
 * message inside it still goes as plain text, exactly as written.
 *
 * Only for the official API: the WhatsApp Web bridge has no such rule.
 */

require_once __DIR__ . '/_wa.php';

if (!function_exists('waMetaCatalog')) {

/** The prefix for this business's template names, e.g. "mascardi". */
function waMetaPrefix(): string
{
    $w = strtolower(trim(explode(' ', trim((string)getSetting('company_name', 'business')))[0] ?? ''));
    $w = trim(preg_replace('/[^a-z0-9]+/', '_', $w), '_');
    return $w !== '' ? substr($w, 0, 20) : 'business';
}

/** The templates the system uses. */
function waMetaCatalog(): array
{
    $co = (string)getSetting('company_name', 'our team');
    $p  = waMetaPrefix();
    return [
        'account_update' => [
            'name' => $p . '_account_update', 'category' => 'UTILITY', 'lang' => 'en',
            'label' => 'Account updates',
            'use' => 'Reservations, payments, invoices, quotations, bookings, deliveries, statements and messages from the team',
            'body' => "Hello {{1}}, here is an update from {{2}} about your {{3}}:\n\n{{4}}\n\nReply to this message if you have any questions.",
            'example' => ['Jane', $co, 'invoice', 'Your invoice INV-0042 for KES 12,500 is ready. You can view it here: https://example.com/invoice'],
        ],
        'payment_reminder' => [
            'name' => $p . '_payment_reminder', 'category' => 'UTILITY', 'lang' => 'en',
            'label' => 'Payment reminders',
            'use' => 'Balance reminders, and invoices due or overdue',
            'body' => "Hello {{1}}, this is a friendly reminder from {{2}}.\n\n{{3}}\n\nIf you have already paid, thank you, and please ignore this message.",
            'example' => ['Jane', $co, 'Invoice INV-0042 has KES 12,500 still to pay. It was due on 5 January.'],
        ],
        'lead_followup' => [
            'name' => $p . '_follow_up', 'category' => 'MARKETING', 'lang' => 'en',
            'label' => 'Follow-ups to enquiries',
            'use' => 'Automatic follow-ups to leads and website enquiries',
            'body' => "Hello {{1}}, {{2}} here.\n\n{{3}}\n\nReply to this message and we will be glad to help.",
            'example' => ['Jane', $co, 'We have new arrivals that match what you were looking for. Would you like the details?'],
        ],
    ];
}

/** Which template a message about $refType goes on, and the topic it names. [key, topic] or null. */
function waMetaForEvent(string $refType): ?array
{
    if (in_array($refType, ['otp', 'test', ''], true)) return null;
    if (str_starts_with($refType, 'lead_auto') || in_array($refType, ['lead_followup', 'showroom_inquiry'], true)) return ['lead_followup', ''];
    if (in_array($refType, ['reminder', 'invoice_due', 'instalment'], true)) return ['payment_reminder', ''];
    if ($refType === 'finance_plan') return ['account_update', 'finance plan'];
    $topic = [
        'reservation' => 'car reservation', 'deposit' => 'payment', 'payment' => 'payment', 'quotation' => 'quotation',
        'invoice' => 'invoice', 'booking' => 'service booking', 'delivery' => 'new car', 'statement' => 'account statement',
        'monthly_statement' => 'account statement', 'service_due' => 'car service', 'job' => 'car service', 'sale' => 'car purchase',
    ][$refType] ?? 'account';
    return ['account_update', $topic];
}

function waMetaSchema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS wa_meta_templates (
            tkey       VARCHAR(40) NOT NULL PRIMARY KEY,
            name       VARCHAR(120) NOT NULL,
            status     VARCHAR(30) NOT NULL DEFAULT 'NOT_SUBMITTED',
            category   VARCHAR(30) NULL,
            meta_id    VARCHAR(60) NULL,
            reason     VARCHAR(255) NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (\Throwable $e) { error_log('waMetaSchema: ' . $e->getMessage()); }
}

/** [key => row] of what Meta last said about each template. */
function waMetaStatuses(PDO $db): array
{
    waMetaSchema($db);
    $out = [];
    try { foreach ($db->query("SELECT * FROM wa_meta_templates")->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['tkey']] = $r; }
    catch (\Throwable $e) {}
    return $out;
}

function waMetaSave(PDO $db, string $key, string $name, string $status, ?string $category, ?string $metaId, ?string $reason): void
{
    waMetaSchema($db);
    try {
        $db->prepare("INSERT INTO wa_meta_templates (tkey, name, status, category, meta_id, reason) VALUES (?,?,?,?,?,?)
                      ON DUPLICATE KEY UPDATE name = VALUES(name), status = VALUES(status), category = COALESCE(VALUES(category), category),
                                              meta_id = COALESCE(VALUES(meta_id), meta_id), reason = VALUES(reason)")
           ->execute([$key, $name, strtoupper($status), $category, $metaId, $reason !== null ? mb_substr($reason, 0, 255) : null]);
    } catch (\Throwable $e) { error_log('waMetaSave: ' . $e->getMessage()); }
}

/**
 * Sends one template to Meta for review.
 * @return array{ok:bool, error:string, status:string}
 */
function waMetaSubmit(PDO $db, string $key, ?string $waba = null): array
{
    $cat = waMetaCatalog()[$key] ?? null;
    if (!$cat) return ['ok' => false, 'error' => 'Unknown template.', 'status' => '', 'wrong_target' => false];
    $waba = trim((string)($waba ?? waConfig()['waba_id'] ?? ''));
    if ($waba === '') return ['ok' => false, 'error' => 'The WhatsApp Business Account ID is not set.', 'status' => '', 'wrong_target' => false];
    $r = waCloudGraph('POST', $waba . '/message_templates', [], [
        'name' => $cat['name'], 'language' => $cat['lang'], 'category' => $cat['category'],
        'components' => [['type' => 'BODY', 'text' => $cat['body'], 'example' => ['body_text' => [$cat['example']]]]],
    ]);
    if ($r['ok'] && !empty($r['data']['id'])) {
        $status = (string)($r['data']['status'] ?? 'PENDING');
        waMetaSave($db, $key, $cat['name'], $status, (string)($r['data']['category'] ?? $cat['category']), (string)$r['data']['id'], null);
        return ['ok' => true, 'error' => '', 'status' => $status, 'wrong_target' => false];
    }
    // Not a business account this token can manage: the caller repairs it once (waMetaRepairTarget).
    if (waMetaWrongTarget($r)) {
        return ['ok' => false, 'error' => (string)($r['data']['error']['message'] ?? $r['error']), 'status' => '', 'wrong_target' => true];
    }
    $msg = (string)($r['data']['error']['error_user_msg'] ?? $r['data']['error']['message'] ?? $r['error']);
    // Already there (submitted before, from here or by hand): read where it stands.
    if (stripos($msg, 'already') !== false || in_array((int)($r['data']['error']['error_subcode'] ?? 0), [2388023, 2388024], true)) {
        waMetaSync($db, $waba);
        $st = waMetaStatuses($db)[$key]['status'] ?? 'PENDING';
        return ['ok' => true, 'error' => '', 'status' => $st, 'wrong_target' => false];
    }
    return ['ok' => false, 'error' => $msg !== '' ? $msg : 'Meta did not accept the template.', 'status' => '', 'wrong_target' => false];
}

/**
 * Meta's answer when the id the templates were sent to is not a WhatsApp
 * Business Account this token can manage: "(#100) Unsupported post request.
 * Object with ID '…' does not exist, cannot be loaded due to missing
 * permissions, or does not support this operation" (code 100, subcode 33), or
 * "Tried accessing nonexisting field". Usually the phone number id, the app id
 * or the business portfolio id saved in place of the account id; sometimes a
 * token without the whatsapp_business_management permission.
 */
function waMetaWrongTarget(array $r): bool
{
    $e   = (array)($r['data']['error'] ?? []);
    $msg = strtolower((string)($e['message'] ?? $r['error'] ?? ''));
    if ((int)($e['code'] ?? 0) !== 100) return false;
    return (int)($e['error_subcode'] ?? 0) === 33
        || str_contains($msg, 'does not exist')
        || str_contains($msg, 'nonexisting field')
        || str_contains($msg, 'unsupported post request')
        || str_contains($msg, 'unsupported get request');
}

/** The permissions the access token carries, or null if Meta would not say. */
function waMetaTokenScopes(): ?array
{
    $c = waConfig();
    if (($c['token'] ?? '') === '') return null;
    $d = waCloudGraph('GET', 'debug_token', ['input_token' => $c['token']]);
    if (!$d['ok'] || !isset($d['data']['data']['scopes'])) return null;
    return array_values(array_map('strval', (array)$d['data']['data']['scopes']));
}

/**
 * After Meta has refused the business account id: find the right one and save
 * it, or say plainly what is wrong. Run once per click, not once per template.
 *
 * The account is looked up as the connect page looks it up (waCloudFindWaba():
 * Meta's own webhook calls, the token, the business portfolio), and is only
 * believed if it lists this phone number.
 *
 * @return array{fixed:bool, waba_id:string, was:string, saved?:bool, error:string}
 */
function waMetaRepairTarget(PDO $db): array
{
    $c     = waConfig();
    $saved = (string)(preg_replace('/\D+/', '', (string)($c['waba_id'] ?? '')) ?? '');
    $f     = waCloudFindWaba();
    if ($f['ok'] && $f['waba_id'] !== '' && $f['waba_id'] !== $saved) {
        // Used for this click whether or not it can be saved; saved so the next one uses it too.
        $kept = true;
        try {
            $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('wa_cloud_waba_id', ?)
                          ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
               ->execute([$f['waba_id']]);
            if (function_exists('logActivity')) {
                logActivity('update', 'settings', 0, 'WhatsApp business account id corrected to ' . $f['waba_id']
                    . ', found ' . $f['how'] . ($saved !== '' ? ' (it was ' . $saved . ', which Meta would not accept for templates)' : '') . '.');
            }
        } catch (\Throwable $e) {
            $kept = false;
            error_log('waMetaRepairTarget: ' . $e->getMessage());
        }
        return ['fixed' => true, 'waba_id' => $f['waba_id'], 'was' => $saved, 'saved' => $kept, 'error' => ''];
    }

    $scopes = waMetaTokenScopes();
    $noMgmt = $scopes !== null && !in_array('whatsapp_business_management', $scopes, true);
    if ($saved !== '' && $saved === (string)($c['phone_id'] ?? '')) {
        $why = 'The WhatsApp Business Account ID saved below (' . $saved . ') is the phone number ID. '
             . 'In Meta\'s WhatsApp Manager the WhatsApp Business Account ID is a different number, shown at the top of the account.';
    } elseif ($noMgmt) {
        $why = 'The access token is not allowed to manage message templates: it does not carry the whatsapp_business_management permission. '
             . 'In Meta Business Settings, create a System User token with whatsapp_business_management and whatsapp_business_messaging, '
             . 'give that system user the WhatsApp account, and paste the token in the Official API settings below.';
    } elseif ($f['ok']) {
        // The account found is the one saved: the id is right, the token may not change it.
        $why = 'Business account ' . $saved . ' is the right one, but Meta would not let this access token add templates to it. '
             . 'The token needs full control of that WhatsApp account with the whatsapp_business_management permission '
             . '(a System User token in Meta Business Settings, with the WhatsApp account assigned to the system user).';
    } else {
        $why = ($saved !== '' ? $saved . ' is not' : 'There is no') . ' WhatsApp Business Account that this access token can reach. '
             . 'Check the ID in Meta\'s WhatsApp Manager: it is the WhatsApp Business Account ID, not the phone number ID, the app ID '
             . 'or the business portfolio ID.' . ($f['error'] !== '' ? ' (Looking it up: ' . $f['error'] . ')' : '');
    }
    return ['fixed' => false, 'waba_id' => $saved, 'was' => $saved, 'saved' => false, 'error' => $why];
}

/**
 * Reads every template's status from Meta.
 * @return array{ok:bool, error:string}
 */
function waMetaSync(PDO $db, ?string $waba = null): array
{
    $waba = trim((string)($waba ?? waConfig()['waba_id'] ?? ''));
    if ($waba === '') return ['ok' => false, 'error' => 'The WhatsApp Business Account ID is not set.', 'wrong_target' => false];
    $r = waCloudGraph('GET', $waba . '/message_templates', ['fields' => 'name,status,category,language,rejected_reason,id', 'limit' => 200]);
    if (!$r['ok']) return ['ok' => false, 'error' => (string)($r['data']['error']['message'] ?? $r['error']), 'wrong_target' => waMetaWrongTarget($r)];
    $byName = [];
    foreach ((array)($r['data']['data'] ?? []) as $t) if (($t['language'] ?? '') === 'en') $byName[(string)$t['name']] = $t;
    foreach (waMetaCatalog() as $key => $cat) {
        if (isset($byName[$cat['name']])) {
            $t = $byName[$cat['name']];
            $why = (string)($t['rejected_reason'] ?? '');
            waMetaSave($db, $key, $cat['name'], (string)$t['status'], (string)($t['category'] ?? ''), (string)($t['id'] ?? ''), $why !== '' && $why !== 'NONE' ? $why : null);
        }
    }
    return ['ok' => true, 'error' => '', 'wrong_target' => false];
}

/** Whether the customer wrote in the last 23 hours (an hour's margin on Meta's 24). */
function waMetaInWindow(PDO $db, int $convId): bool
{
    try {
        $st = $db->prepare("SELECT MAX(sent_at) >= NOW() - INTERVAL 23 HOUR FROM wa_messages WHERE conversation_id = ? AND direction = 'in'");
        $st->execute([$convId]);
        return (bool)$st->fetchColumn();
    } catch (\Throwable $e) { return false; }
}

/** One line of a template value: Meta refuses new lines, tabs and long runs of spaces in one. */
function waMetaParam(string $s, int $max = 700): string
{
    $s = trim(preg_replace('/\s+/u', ' ', $s));
    return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max - 1)) . '…' : ($s !== '' ? $s : '-');
}

/** The system's text without the greeting and sign-off the template already has. */
function waMetaCore(string $text): string
{
    $t = trim($text);
    // A bold subject line first (*Payment received*) is kept; the greeting under it goes.
    $subject = '';
    if (preg_match('/^(\*[^*\n]{1,120}\*)\s*\n+([\s\S]*)$/u', $t, $m)) { $subject = $m[1]; $t = $m[2]; }
    $t = preg_replace('/^\s*(dear|hello|hi|hey|habari)\s+[^,\n]{1,40},\s*/iu', '', (string)$t);
    $t = preg_replace('/\n\s*(kind regards|best regards|warm regards|regards)\s*,?[\s\S]*$/iu', '', (string)$t);
    $t = trim((string)$t);
    if ($t !== '') $t = mb_strtoupper(mb_substr($t, 0, 1)) . mb_substr($t, 1);
    return $subject !== '' ? $subject . "\n" . $t : $t;
}

/** The first name to greet: the client on file, the thread's name, or "there". */
function waMetaFirstName(PDO $db, array $conv): string
{
    $name = '';
    try {
        require_once __DIR__ . '/../../includes/client_notify.php';
        $c = cnClientByPhone($db, (string)($conv['phone'] ?? waChatPhone((string)$conv['chat_id'])));
        if ($c) $name = (string)$c['name'];
    } catch (\Throwable $e) {}
    if ($name === '' && !empty($conv['name']) && !preg_match('/^\+?[\d\s-]+$/', (string)$conv['name'])) $name = (string)$conv['name'];
    $first = trim(explode(' ', trim($name))[0] ?? '');
    return $first !== '' ? $first : 'there';
}

/** Sends a template through the official API. */
function waDriverSendTemplate(string $chatId, string $name, string $lang, array $params): array
{
    if (waProvider() !== 'cloud' || !waConfigured()) return ['ok' => false, 'id' => '', 'error' => 'Templates need the official WhatsApp API.'];
    $c = waConfig();
    $r = waHttp('POST', waCloudApi() . $c['phone_id'] . '/messages', [
        'headers' => ['Authorization: Bearer ' . $c['token']],
        'json'    => ['messaging_product' => 'whatsapp', 'to' => $chatId, 'type' => 'template',
                      'template' => ['name' => $name, 'language' => ['code' => $lang],
                                     'components' => [['type' => 'body', 'parameters' => array_map(static fn($v) => ['type' => 'text', 'text' => (string)$v], $params)]]]],
    ]);
    if (!$r['ok']) return ['ok' => false, 'id' => '', 'error' => waCloudSendError($r)];
    $id = (string)($r['data']['messages'][0]['id'] ?? '');
    return $id !== '' ? ['ok' => true, 'id' => $id, 'error' => ''] : ['ok' => false, 'id' => '', 'error' => 'Meta accepted the template but returned no message id.'];
}

/**
 * Sends $message on the approved template for $refType, recorded in the thread
 * as the customer will read it. Null when no approved template fits (the
 * caller then sends plain text, as before).
 * @return array{ok:bool, error:string, message_id:int}|null
 */
function waMetaSendForEvent(PDO $db, array $conv, string $refType, string $message): ?array
{
    if (getSetting('wa_meta_templates_on', '1') !== '1') return null;
    $map = waMetaForEvent($refType);
    if (!$map) return null;
    [$key, $topic] = $map;
    $cat = waMetaCatalog()[$key];
    $st  = waMetaStatuses($db)[$key] ?? null;
    if (!$st || strtoupper((string)$st['status']) !== 'APPROVED') return null;

    $co    = (string)getSetting('company_name', 'our team');
    $first = waMetaFirstName($db, $conv);
    $core  = waMetaParam(waMetaCore($message));
    $params = match ($key) {
        'account_update'   => [$first, $co, $topic, $core],
        default            => [$first, $co, $core],
    };
    $rendered = $cat['body'];
    foreach ($params as $i => $v) $rendered = str_replace('{{' . ($i + 1) . '}}', $v, $rendered);

    $rowId = waRecordOutbound($db, (int)$conv['id'], 'text', $rendered, null, null, null);
    $r = waDriverSendTemplate((string)$conv['chat_id'], $cat['name'], $cat['lang'], $params);
    waSettleOutbound($db, $rowId, $r);
    waTouch($db, (int)$conv['id'], $rendered);
    return ['ok' => $r['ok'], 'error' => $r['error'], 'message_id' => $rowId];
}

} // function_exists('waMetaCatalog')
