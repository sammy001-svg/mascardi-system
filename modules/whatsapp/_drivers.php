<?php
/**
 * WhatsApp — the connection, behind one interface.
 *
 * Two ways to reach WhatsApp, and they are not alike:
 *
 *   green  A relay of WhatsApp Web. An admin scans a QR code once with the
 *          company phone and the whole team sends through that number, keeping
 *          the number and the chat history the yard already uses. It is not
 *          sanctioned by Meta, so the number can be banned, and it is a paid
 *          monthly dependency on somebody else's servers.
 *
 *   cloud  Meta's official API. No QR: a dedicated number is verified with Meta
 *          and can no longer be used in the ordinary WhatsApp app. No ban risk
 *          and real delivery receipts, but a conversation can only be OPENED
 *          with a template Meta approved in advance, and free-form replies stop
 *          24 hours after the customer last wrote.
 *
 * Everything above this file — the inbox, the permissions, the documents, the
 * history — is written against the interface, not against either of them. The
 * yard goes live today on the QR bridge and can move to the official API from
 * Settings later without any of that being rebuilt.
 *
 * The interface is deliberately small, because every function here has to be
 * implementable by both:
 *
 *   waDriverStatus()   where the connection stands, and a QR if one is wanted
 *   waDriverSendText() send words
 *   waDriverSendFile() send a file, by upload — never by public link
 *   waDriverInbound()  turn a provider's webhook into one shape
 *
 * Files are uploaded as bytes rather than handed over as a URL on purpose. The
 * obvious shortcut is to give the provider a link to the document on this
 * server, which means publishing a customer's invoice at a guessable address
 * for anyone who finds it. Uploading costs a little bandwidth and leaks nothing.
 */

if (!function_exists('waProvider')) {

require_once __DIR__ . '/../../includes/functions.php';

/** Which connection is live. Anything unrecognised falls back to the bridge. */
function waProvider(): string
{
    $p = strtolower(trim((string)getSetting('wa_provider', 'green')));
    return in_array($p, ['green', 'cloud'], true) ? $p : 'green';
}

/** The credentials for whichever provider is live. */
function waConfig(): array
{
    if (waProvider() === 'cloud') {
        return [
            'provider' => 'cloud',
            'phone_id' => trim((string)getSetting('wa_cloud_phone_id', '')),
            'token'    => trim((string)getSetting('wa_cloud_token', '')),
            'waba_id'  => trim((string)getSetting('wa_cloud_waba_id', '')),
        ];
    }
    return [
        'provider' => 'green',
        'instance' => trim((string)getSetting('wa_green_instance', '')),
        'token'    => trim((string)getSetting('wa_green_token', '')),
        'host'     => rtrim((string)getSetting('wa_green_host', 'https://api.greenapi.com'), '/'),
    ];
}

/** Whether there is enough configuration to try at all. */
function waConfigured(): bool
{
    $c = waConfig();
    return $c['provider'] === 'cloud'
        ? ($c['phone_id'] !== '' && $c['token'] !== '')
        : ($c['instance'] !== '' && $c['token'] !== '');
}

/** A human name for the live provider, for screens and logs. */
function waProviderLabel(?string $p = null): string
{
    return ($p ?? waProvider()) === 'cloud'
        ? 'Meta Cloud API (official)'
        : 'WhatsApp Web bridge (QR)';
}

// ── Phone numbers ────────────────────────────────────────────────────────────

/**
 * The dialling code, with a sanity check the settings form cannot be trusted for.
 *
 * Somebody typed the company's whole WhatsApp number into the country-code box —
 * an easy thing to do, and nothing pushed back. Every number then entered as
 * 07… became the company number with a mobile stuck on the end, twenty-one
 * digits long, and was refused with "that does not look like a usable phone
 * number" — about the least helpful sentence available, since the number was
 * perfectly fine and the fault was three screens away in a settings field.
 *
 * No country code is longer than four digits, so anything longer is not one.
 */
function waCountryCode(): string
{
    $raw = preg_replace('/\D+/', '', (string)getSetting('wa_country_code', '254')) ?? '';
    if ($raw === '' || strlen($raw) > 4) {
        if ($raw !== '') {
            error_log('waCountryCode: "' . $raw . '" is not a dialling code — using 254. '
                    . 'Check the country code on the WhatsApp setup page.');
        }
        return '254';
    }
    return $raw;
}
/**
 * A phone number as WhatsApp wants it: digits only, full country code, no plus.
 *
 * Kenyan numbers arrive written every way there is — 0712…, +254712…, 254712…,
 * 0112… — and a number that is one character out simply never arrives, with no
 * error to notice. So the shapes are normalised here, once, rather than at each
 * of the places that sends.
 *
 * The yard sells to people abroad, so a number is not assumed to be Kenyan. The
 * rule is the one people actually follow when they write a number down:
 *
 *   A leading + or 00 means the country code is already there. Whatever
 *   follows is used as given, and the local code is never added to it.
 *
 *   A single leading 0 is a trunk prefix, which only has meaning inside a
 *   country, so it is read as local and the yard's own code replaces it.
 *
 *   Nine bare digits is a Kenyan mobile with the 0 left off.
 *
 *   Anything else already carries a country code.
 *
 * The one shape that used to come out wrong is the written form "+44 (0)7911
 * 123456" — how a great many people outside Kenya write their own number. The
 * bracketed 0 is an instruction to the reader, not part of the number, and
 * stripping punctuation first turned it into 4407911123456: a number nobody
 * has. It is removed before the digits are read.
 */
function waNormalisePhone(string $raw): ?string
{
    $raw = trim($raw);

    // "+44 (0)7911 …" — the bracketed trunk prefix is a note to the reader and
    // is dropped, rather than becoming a digit in the middle of the number.
    $raw = preg_replace('/\((\s*0\s*)\)/', '', $raw) ?? $raw;

    // Whether the country code is already present has to be decided before the
    // punctuation goes, because the + is the only thing that says so.
    $international = str_starts_with($raw, '+');

    $d = preg_replace('/\D+/', '', $raw) ?? '';
    if ($d === '') return null;

    // Order matters. "00" has to be tested before the single "0", or
    // 00254712345678 is read as a local number and comes out as
    // 2540254712345678 — long enough to be refused, so the message simply
    // never goes anywhere and nobody is told why.
    if (str_starts_with($d, '00')) {
        $d = substr($d, 2);
        $international = true;
    }

    if (!$international) {
        $cc = waCountryCode();
        // 0712345678 → 254712345678
        if (str_starts_with($d, '0'))      $d = $cc . substr($d, 1);
        // 712345678 (nine digits, no leading zero) → 254712345678
        elseif (strlen($d) === 9)          $d = $cc . $d;
    }

    // E.164 allows up to fifteen digits. The floor is eight rather than ten
    // because some countries' full international numbers are genuinely that
    // short, and refusing them meant the yard simply could not message anyone
    // there. Short enough to be a typo is still refused.
    return (strlen($d) >= 8 && strlen($d) <= 15) ? $d : null;
}

/** The provider's address for a number. */
function waChatId(string $phone): ?string
{
    $n = waNormalisePhone($phone);
    if ($n === null) return null;
    return waProvider() === 'cloud' ? $n : $n . '@c.us';
}

/** A chat id back to a plain number, for display and for matching clients. */
function waChatPhone(string $chatId): string
{
    return preg_replace('/\D+/', '', explode('@', $chatId)[0]) ?? '';
}

// ── HTTP ─────────────────────────────────────────────────────────────────────

/**
 * One request, with the failure modes named.
 *
 * Providers go down, tokens expire and somebody's DNS breaks. Each of those
 * wants a different sentence on screen, and "Something went wrong" sends a
 * person to look in the wrong place.
 */
function waHttp(string $method, string $url, array $opts = []): array
{
    $ch = curl_init($url);
    $headers = $opts['headers'] ?? [];
    $curl = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => (int)($opts['timeout'] ?? 25),
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_CUSTOMREQUEST  => $method,
    ];
    if (isset($opts['json'])) {
        $curl[CURLOPT_POSTFIELDS] = json_encode($opts['json'], JSON_UNESCAPED_UNICODE);
        $headers[] = 'Content-Type: application/json';
    } elseif (isset($opts['multipart'])) {
        $curl[CURLOPT_POSTFIELDS] = $opts['multipart'];
    }
    if ($headers) $curl[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $curl);

    $raw  = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false) {
        return ['ok' => false, 'code' => 0, 'error' => 'Could not reach WhatsApp: ' . $err, 'data' => []];
    }
    $data = json_decode((string)$raw, true);
    if (!is_array($data)) $data = ['raw' => (string)$raw];

    if ($code === 401 || $code === 403) {
        return ['ok' => false, 'code' => $code, 'data' => $data,
                'error' => 'WhatsApp rejected the credentials. Check the connection settings.'];
    }
    if ($code === 429) {
        return ['ok' => false, 'code' => $code, 'data' => $data,
                'error' => 'WhatsApp is rate limiting us. Wait a moment and try again.'];
    }
    // 466 is the bridge's own code for an account that has stopped being
    // allowed to send: the plan's message quota is used up, or the subscription
    // has lapsed, or the instance has been disabled. It is not about the
    // recipient and nothing about the message will change it, which makes it
    // the most misleading failure of the lot — everything simply stops, and
    // every other explanation on offer points somewhere innocent.
    if ($code === 466) {
        $said = trim((string)($data['message'] ?? ''));
        return ['ok' => false, 'code' => $code, 'data' => $data,
                'error' => 'The WhatsApp provider has stopped accepting messages on this account '
                         . '— the plan\'s quota is used up, the subscription has lapsed, or the '
                         . 'instance has been disabled. Nothing will send, to anybody, until that '
                         . 'is sorted out in the provider\'s console.'
                         . ($said !== '' ? ' It said: ' . $said . '.' : '')];
    }
    if ($code >= 400) {
        $msg = $data['message'] ?? ($data['error']['message'] ?? ('HTTP ' . $code));
        return ['ok' => false, 'code' => $code, 'data' => $data, 'error' => (string)$msg];
    }
    return ['ok' => true, 'code' => $code, 'data' => $data, 'error' => ''];
}

/**
 * The provider's settings, fetched once per request.
 *
 * Both the status band and the receiving panel want this, and providers rate
 * limit. Asking twice on one page load earned a 429 on the second call, which
 * made the receiving panel report a problem that did not exist — the worst kind
 * of diagnostic, because it sends somebody to fix something that was fine.
 */
function waGreenSettings(bool $fresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$fresh) return $cache;
    return $cache = waHttp('GET', waGreenUrl('getSettings'));
}
/** The base of a Green API call. */
function waGreenUrl(string $method): string
{
    $c = waConfig();
    return $c['host'] . '/waInstance' . $c['instance'] . '/' . $method . '/' . $c['token'];
}

/**
 * Does this number have WhatsApp?
 *
 * Not every phone number does, and one that does not is the commonest reason a
 * message to a real, correctly typed number never arrives. The provider will
 * usually take the request anyway, so from here it looks like any other send
 * until it quietly fails — which is how "not delivered" ends up on screen with
 * no reason beside it.
 *
 * Asked only when something has already gone wrong, or when a person is about
 * to start a conversation. It is a paid call on most plans and there is no
 * sense spending one on every message to a customer we talk to daily.
 *
 * @return array{known:bool, exists:bool, error:string}
 */
function waDriverCheckNumber(string $phone): array
{
    $none = ['known' => false, 'exists' => false, 'error' => ''];
    $n = waNormalisePhone($phone);
    if ($n === null) return array_merge($none, ['error' => 'That is not a usable phone number.']);
    if (!waConfigured()) return $none;

    // Only the bridge can answer this. Meta has no equivalent that a phone
    // number token may call, so the official API simply does not know.
    if (waProvider() === 'cloud') return $none;

    $r = waHttp('POST', waGreenUrl('checkWhatsapp'), [
        'json'    => ['phoneNumber' => (int)$n],
        'timeout' => 20,
    ]);
    if (!$r['ok']) return array_merge($none, ['error' => $r['error']]);
    if (!array_key_exists('existsWhatsapp', $r['data'])) return $none;

    // An instance that is out of quota or disabled answers this call without
    // being able to look anything up, and a false from it means "I could not
    // check", not "this person has no WhatsApp". Treated as knowledge it turns
    // a billing problem into an accusation about the customer's phone.
    $exists = (bool)$r['data']['existsWhatsapp'];
    if (!$exists) {
        $state = waHttp('GET', waGreenUrl('getStateInstance'), ['timeout' => 15]);
        $live  = $state['ok'] && strtolower((string)($state['data']['stateInstance'] ?? '')) === 'authorized';
        if (!$live) return array_merge($none, ['error' => 'The provider could not check that number.']);
    }

    return ['known' => true, 'exists' => $exists, 'error' => ''];
}

/**
 * Why a send failed, in words somebody can act on.
 *
 * The provider's own message is kept — it is the truth of what happened — but
 * on its own it is often a status code, and the single most likely cause is one
 * it never mentions: the number does not have WhatsApp. So that is checked and
 * said plainly.
 */
function waSendFailureReason(string $chatId, string $providerSaid, int $code = 0): string
{
    $said = trim($providerSaid);

    // Some failures are about the account or the connection, not about who the
    // message was addressed to, and for those the provider has already given
    // the real answer. Asking "does this number have WhatsApp" on top of one of
    // them, and leading with whatever comes back, buries the truth under a
    // guess: an account out of quota was being reported as a bad number, which
    // sent somebody to check a number that was perfectly fine while every
    // message in the yard silently failed.
    //
    // 0 is a transport failure, 401/403 credentials, 429 rate limiting, 466 the
    // account being cut off. None of them are the recipient's doing.
    if (in_array($code, [0, 401, 403, 429, 466], true)) {
        return $said !== '' ? $said : 'The provider would not say why.';
    }

    try {
        $c = waDriverCheckNumber(waChatPhone($chatId));
        if ($c['known'] && !$c['exists']) {
            return 'That number does not have WhatsApp, so the message cannot be delivered. '
                 . 'Check the number, or reach them another way.'
                 . ($said !== '' ? ' (The provider said: ' . $said . ')' : '');
        }
    } catch (\Throwable $e) {
        // The check is a courtesy. Its failure must not replace the real reason.
    }

    return $said !== '' ? $said : 'The provider would not say why.';
}

// ── Where the connection stands ──────────────────────────────────────────────

/**
 * @return array{state:string, label:string, qr:?string, phone:string, detail:string}
 *   state is one of: connected · scan · starting · blocked · unconfigured · error
 */
function waDriverStatus(bool $wantQr = false): array
{
    $none = ['state' => 'unconfigured', 'label' => 'Not connected', 'qr' => null,
             'phone' => '', 'detail' => 'No WhatsApp connection has been set up yet.'];
    if (!waConfigured()) return $none;

    if (waProvider() === 'cloud') {
        // There is no QR and nothing to scan: the number is either verified with
        // Meta or it is not, and the only way to find out is to ask. The same
        // request carries the display-name state, which decides whether a
        // message can leave at all -- so a number that cannot send is never
        // shown here as simply "Connected".
        $n = waCloudNumberInfo();
        if (!$n['ok']) {
            return ['state' => 'error', 'label' => 'Not connected', 'qr' => null,
                    'phone' => '', 'detail' => $n['error']];
        }

        $who = $n['name'] !== '' ? $n['name'] : 'this business';

        // A token without permission stops everything, approved name or not,
        // so it is named first rather than hidden behind the display name.
        if ($auth = waAuthTrouble()) {
            return [
                'state'  => 'blocked',
                'label'  => 'Access token not allowed to send',
                'qr'     => null,
                'phone'  => $n['display_number'],
                'detail' => 'Meta refused ' . $auth['n'] . ' message' . ($auth['n'] === 1 ? '' : 's')
                          . ' in the last 7 days because the access token has no permission for this '
                          . 'WhatsApp account. This is separate from the display name: replace the token '
                          . '(WhatsApp Setup → Permanent access token) with a system-user token that has '
                          . 'the WhatsApp account assigned and whatsapp_business_messaging ticked.',
            ];
        }

        if (!$n['can_send']) {
            // Meta's last decision, as its webhook delivered it. Approved but
            // still refusing means the number has not been registered again,
            // which is the one step left.
            $upd = json_decode((string)getSetting('wa_cloud_name_update', ''), true);
            if (is_array($upd) && ($upd['decision'] ?? '') === 'APPROVED'
                && $n['name_status'] !== 'PENDING_REVIEW' && $n['new_status'] !== 'PENDING_REVIEW') {
                return [
                    'state'  => 'blocked',
                    'label'  => 'One step left',
                    'qr'     => null,
                    'phone'  => $n['display_number'],
                    'detail' => 'Meta approved the display name "' . ($upd['name'] ?? $who) . '". '
                              . 'Re-register the number under WhatsApp → Connection → Sending '
                              . 'and messages start going.',
                ];
            }
            if ($n['new_status'] === 'PENDING_REVIEW' && $n['name_status'] !== 'PENDING_REVIEW') {
                return [
                    'state'  => 'blocked',
                    'label'  => 'Waiting on Meta',
                    'qr'     => null,
                    'phone'  => $n['display_number'],
                    'detail' => 'Meta is reviewing the display name "' . ($n['new_name'] ?: $who) . '". '
                              . 'Messages are refused until it is approved. Meta publishes no review '
                              . 'time; most names are decided within two working days.',
                ];
            }
            return [
                'state'  => 'blocked',
                'label'  => $n['name_status'] === 'PENDING_REVIEW' ? 'Waiting on Meta' : 'Cannot send',
                'qr'     => null,
                'phone'  => $n['display_number'],
                'detail' => match ($n['name_status']) {
                    'PENDING_REVIEW' => 'Meta is reviewing the display name "' . $who . '". '
                                      . 'Messages will be refused until it is approved. Meta publishes '
                                      . 'no review time; most names are decided within two working days.',
                    'DECLINED'       => 'Meta declined the display name "' . $who . '", so no '
                                      . 'message will send. Submit a different one in WhatsApp '
                                      . 'Manager — it has to match the business name customers know.',
                    'EXPIRED'        => 'The approval of the display name "' . $who . '" has '
                                      . 'expired. Submit it again in WhatsApp Manager.',
                    'NONE',
                    'NON_EXISTS'     => 'Meta has no approved display name on record for this number, '
                                      . 'so it refuses every message (error 131037). Submit the name from '
                                      . 'WhatsApp → Connection → Sending; once Meta approves it, re-register '
                                      . 'the number there and sending starts.',
                    default          => 'Meta will not accept messages from this number yet: the '
                                      . 'display name is ' . $n['name_label'] . '.',
                },
            ];
        }

        return ['state' => 'connected', 'label' => 'Connected',
                'qr' => null,
                'phone' => $n['display_number'],
                'detail' => 'Verified as ' . $who
                          . ($n['quality'] !== '' && strtoupper($n['quality']) !== 'UNKNOWN'
                                ? '. Meta rates the number\'s quality ' . strtolower($n['quality']) . '.'
                                : '.')];
    }

    $r = waHttp('GET', waGreenUrl('getStateInstance'));
    if (!$r['ok']) {
        return ['state' => 'error', 'label' => 'Not connected', 'qr' => null,
                'phone' => '', 'detail' => $r['error']];
    }
    $state = (string)($r['data']['stateInstance'] ?? '');

    if ($state === 'authorized') {
        $phone = '';
        $s = waGreenSettings();
        if ($s['ok']) $phone = waChatPhone((string)($s['data']['wid'] ?? ''));
        return ['state' => 'connected', 'label' => 'Connected', 'qr' => null,
                'phone' => $phone,
                'detail' => 'The company phone is linked. Everyone with access can send.'];
    }

    if ($state === 'notAuthorized' || $state === 'starting') {
        $qr = null;
        if ($wantQr && $state === 'notAuthorized') {
            $q = waHttp('GET', waGreenUrl('qr'), ['timeout' => 20]);
            if ($q['ok'] && ($q['data']['type'] ?? '') === 'qrCode') {
                $qr = (string)$q['data']['message'];   // base64 PNG, no data: prefix
            }
        }
        return [
            'state'  => $state === 'starting' ? 'starting' : 'scan',
            'label'  => $state === 'starting' ? 'Starting up' : 'Waiting for a scan',
            'qr'     => $qr,
            'phone'  => '',
            'detail' => $state === 'starting'
                ? 'The connection is waking up. This takes a few seconds.'
                : 'Scan the code with the company phone to link it.',
        ];
    }

    if ($state === 'blocked') {
        return ['state' => 'blocked', 'label' => 'Blocked', 'qr' => null, 'phone' => '',
                'detail' => 'The provider has blocked this instance — usually an unpaid '
                          . 'subscription, sometimes a ban. Check the provider account.'];
    }

    return ['state' => 'error', 'label' => 'Not connected', 'qr' => null, 'phone' => '',
            'detail' => 'WhatsApp reported an unexpected state: ' . ($state ?: 'none') . '.'];
}

/* ────────────────────────────────────────────────────────────────────────────
   The official API, asked about itself
   ────────────────────────────────────────────────────────────────────────────
   Two faults account for almost every "WhatsApp is connected but nothing
   happens", and both were invisible from inside this system until now:

     · The app is not subscribed to the business account. Meta delivers nothing
       at all in that state — not a message, not a delivery receipt — and the
       phone number still looks perfectly healthy on every screen.
     · The number's display name has not been approved. Sending is refused with
       error 131037 and nothing about the message will change it.

   Neither is guessed at here. Both are read from Meta with the token the
   system already holds.
   ──────────────────────────────────────────────────────────────────────────── */

/** The Graph version every call in this file speaks, in one place. */
function waCloudApi(): string
{
    return 'https://graph.facebook.com/v21.0/';
}

/** A Graph call carrying the stored token. */
function waCloudGraph(string $method, string $path, array $query = [], array $json = []): array
{
    $c = waConfig();
    if ($c['provider'] !== 'cloud' || $c['token'] === '') {
        return ['ok' => false, 'code' => 0, 'data' => [],
                'error' => 'The official WhatsApp API is not configured.'];
    }
    $url = waCloudApi() . ltrim($path, '/');
    if ($query) $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);

    $opts = ['headers' => ['Authorization: Bearer ' . $c['token']]];
    if ($json) $opts['json'] = $json;
    return waHttp($method, $url, $opts);
}

/**
 * What Meta says about this phone number — in particular its display name.
 *
 * `name_status` is the field behind error 131037. A number can be verified,
 * registered, healthy and completely unable to send because the name customers
 * would see has never been approved. The dashboard does not put that anywhere
 * obvious, so the first anybody knows of it is a failed send.
 *
 * Cached for the request: the connect page asks more than once.
 *
 * @return array{ok:bool, error:string, name:string, name_status:string,
 *                name_label:string, can_send:bool, verified:bool,
 *                quality:string, display_number:string}
 */
function waCloudNumberInfo(bool $fresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$fresh) return $cache;

    $out = ['ok' => false, 'error' => '', 'name' => '', 'name_status' => '',
            'name_label' => '', 'can_send' => false, 'verified' => false,
            'quality' => '', 'display_number' => '',
            'new_name' => '', 'new_status' => '', 'conn' => ''];

    $c = waConfig();
    if ($c['provider'] !== 'cloud' || $c['phone_id'] === '') {
        return $cache = array_merge($out, ['error' => 'No phone number id is set.']);
    }

    // The name being asked for (new_display_name, new_name_status) sits beside
    // the one in force. Some accounts do not offer every field, and Graph
    // refuses the whole request over one it does not know, so a refusal
    // falls back to the fields every number has.
    $base = 'verified_name,name_status,code_verification_status,quality_rating,display_phone_number';
    $r = waCloudGraph('GET', $c['phone_id'], ['fields' => $base . ',new_display_name,new_name_status,status']);
    if (!$r['ok'] && (int)($r['data']['error']['code'] ?? 0) === 100) {
        $r = waCloudGraph('GET', $c['phone_id'], ['fields' => $base]);
    }
    if (!$r['ok']) {
        return $cache = array_merge($out, ['error' => $r['error']]);
    }

    $d      = $r['data'];
    $status = strtoupper(trim((string)($d['name_status'] ?? '')));

    /* Meta's own words for each state, and whether it lets a message out.
       AVAILABLE_WITHOUT_REVIEW is the one worth spelling out: the name is
       usable now and no approval is pending, which looks alarming written as
       a bare constant but is a perfectly good state to be in.

       NON_EXISTS is not in Meta's documentation, but it is what Meta sends
       for a number that has no display name certificate at all: the same
       position as NONE. Before it was listed here it was shown as the bare
       constant ("the display name is Non exists"), which told nobody what
       to do. */
    $map = [
        'APPROVED'                 => ['Approved', true],
        'AVAILABLE_WITHOUT_REVIEW' => ['Usable — no review needed', true],
        'PENDING_REVIEW'           => ['Waiting for Meta to review it', false],
        'DECLINED'                 => ['Declined by Meta', false],
        'EXPIRED'                  => ['Expired', false],
        'NONE'                     => ['Not approved yet — none on record', false],
        'NON_EXISTS'               => ['Not approved yet — none on record', false],
    ];
    [$label, $canSend] = $map[$status] ?? [($status !== '' ? ucfirst(strtolower(str_replace('_', ' ', $status))) : 'Unknown'), $status === ''];

    return $cache = [
        'ok'             => true,
        'error'          => '',
        'name'           => (string)($d['verified_name'] ?? ''),
        'name_status'    => $status,
        'name_label'     => $label,
        'can_send'       => $canSend,
        'verified'       => strtoupper((string)($d['code_verification_status'] ?? '')) === 'VERIFIED',
        'quality'        => (string)($d['quality_rating'] ?? ''),
        'display_number' => (string)($d['display_phone_number'] ?? ''),
        // The name most recently asked for, and where its review stands.
        'new_name'       => trim((string)($d['new_display_name'] ?? '')),
        'new_status'     => strtoupper(trim((string)($d['new_name_status'] ?? ''))),
        // Meta's connection state for the number (CONNECTED when all is well).
        'conn'           => strtoupper(trim((string)($d['status'] ?? ''))),
    ];
}

/**
 * Ask Meta to review a display name for this number.
 *
 * The same request WhatsApp Manager makes from Profile → Display name, sent
 * with the token the system already holds. Meta allows ten changes in thirty
 * days; the review usually takes from a few hours to two working days, and
 * the answer comes back on the webhook (phone_number_name_update).
 *
 * @return array{ok:bool, error:string}
 */
function waCloudSubmitDisplayName(string $name): array
{
    $c = waConfig();
    if ($c['provider'] !== 'cloud' || $c['phone_id'] === '') {
        return ['ok' => false, 'error' => 'The official API is not configured.'];
    }
    $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
    if (mb_strlen($name) < 3 || mb_strlen($name) > 60) {
        return ['ok' => false, 'error' => 'A display name is between 3 and 60 characters.'];
    }
    if (preg_match('~https?://|www\.|\.(com|co\.ke|ke|net|org)\b~i', $name)) {
        return ['ok' => false, 'error' => 'Meta rejects a display name that contains a web address. '
                                        . 'Use the business name on its own.'];
    }

    // Documented as a query parameter; the body carries the same value for
    // the API versions that read it from there.
    $r = waCloudGraph('POST', $c['phone_id'], ['new_display_name' => $name], ['new_display_name' => $name]);
    if (!$r['ok']) {
        $said = trim((string)($r['data']['error']['error_user_msg'] ?? $r['data']['error']['message'] ?? $r['error']));
        return ['ok' => false, 'error' => 'Meta did not accept the name: ' . ($said !== '' ? $said : 'no reason given.')];
    }
    if (empty($r['data']['success'])) {
        return ['ok' => false, 'error' => 'Meta did not confirm the request.'];
    }
    waCloudNumberInfo(true);
    return ['ok' => true, 'error' => ''];
}

/**
 * Register the number with the Cloud API again.
 *
 * Meta's documented last step after a display name is approved: the name
 * only takes effect, and error 131037 only stops, once the number has been
 * registered again. It is also the cure for a name that shows as approved
 * while messages are still refused. Registering before the approval has no
 * effect.
 *
 * The PIN is the number's two-step verification PIN. If the number has one,
 * it has to be that; if it has none, the PIN given here becomes it. It is
 * not stored anywhere by this system. Meta allows ten registrations per
 * number in 72 hours.
 *
 * @return array{ok:bool, error:string}
 */
function waCloudRegister(string $pin): array
{
    $c = waConfig();
    if ($c['provider'] !== 'cloud' || $c['phone_id'] === '') {
        return ['ok' => false, 'error' => 'The official API is not configured.'];
    }
    if (!preg_match('/^\d{6}$/', $pin)) {
        return ['ok' => false, 'error' => 'The PIN is six digits.'];
    }

    $r = waCloudGraph('POST', $c['phone_id'] . '/register', [],
                      ['messaging_product' => 'whatsapp', 'pin' => $pin]);
    if ($r['ok'] && !empty($r['data']['success'])) {
        waCloudNumberInfo(true);
        return ['ok' => true, 'error' => ''];
    }

    $code = (int)($r['data']['error']['code'] ?? 0);
    $said = trim((string)($r['data']['error']['error_user_msg'] ?? $r['data']['error']['message'] ?? $r['error']));
    $why  = match ($code) {
        133005  => 'That is not the number\'s two-step verification PIN. Use the PIN already set '
                 . 'for this number, or reset it in WhatsApp Manager → Phone numbers → '
                 . 'Settings → Two-step verification.',
        133006  => 'Meta wants the number verified before it is registered. Finish verifying it '
                 . 'in WhatsApp Manager first.',
        133008, 133009
                => 'Too many PIN attempts. Wait a while before trying again.',
        133016  => 'Meta allows ten registrations per number in 72 hours, and that limit has been '
                 . 'reached. Try again after it resets.',
        default => $said !== '' ? $said : 'Meta gave no reason.',
    };
    return ['ok' => false, 'error' => 'Meta did not register the number: ' . $why];
}

/**
 * Whether a Graph failure means the id asked about is not a business
 * account at all ("(#100) Tried accessing nonexisting field (subscribed_apps)"
 * — what Meta says when the id given is, say, the phone number id).
 */
function waCloudNotAWaba(array $r): bool
{
    $msg = strtolower((string)($r['data']['error']['message'] ?? $r['error'] ?? ''));
    return (int)($r['data']['error']['code'] ?? 0) === 100 && str_contains($msg, 'nonexisting field');
}

/**
 * Find the WhatsApp Business Account this number belongs to.
 *
 * The id is easy to copy wrongly: the phone number id sits beside it on
 * Meta's page, and the business portfolio id looks the same. A wrong one
 * breaks the receiving check and the subscribe button while everything
 * else looks fine. So it is found rather than typed, from three places,
 * and each answer is checked against Meta (the account must list this
 * phone number) before it is believed:
 *
 *   1. The account id Meta itself sends with every webhook call (entry[].id),
 *      written down by api/receive.php.
 *   2. The accounts the access token is allowed to manage (debug_token).
 *   3. If the id saved is a business portfolio, the accounts it owns.
 *
 * @return array{ok:bool, waba_id:string, how:string, error:string}
 */
function waCloudFindWaba(): array
{
    $c = waConfig();
    if ($c['provider'] !== 'cloud' || $c['phone_id'] === '' || $c['token'] === '') {
        return ['ok' => false, 'waba_id' => '', 'how' => '', 'error' => 'The official API is not configured.'];
    }

    $cands = [];   // id => how it was found
    $seen  = preg_replace('/\D+/', '', (string)getSetting('wa_cloud_waba_seen', '')) ?? '';
    if ($seen !== '') $cands[$seen] = 'from Meta\'s own messages to this system';

    $dbg = waCloudGraph('GET', 'debug_token', ['input_token' => $c['token']]);
    if ($dbg['ok']) {
        foreach ((array)($dbg['data']['data']['granular_scopes'] ?? []) as $s) {
            if (!in_array((string)($s['scope'] ?? ''), ['whatsapp_business_management', 'whatsapp_business_messaging'], true)) continue;
            foreach ((array)($s['target_ids'] ?? []) as $t) {
                $t = preg_replace('/\D+/', '', (string)$t) ?? '';
                if ($t !== '' && !isset($cands[$t])) $cands[$t] = 'from the access token';
            }
        }
    }

    $saved = preg_replace('/\D+/', '', $c['waba_id']) ?? '';
    if ($saved !== '' && $saved !== $c['phone_id']) {
        foreach (['owned_whatsapp_business_accounts', 'client_whatsapp_business_accounts'] as $edge) {
            $b = waCloudGraph('GET', $saved . '/' . $edge, ['fields' => 'id', 'limit' => 50]);
            if (!$b['ok']) continue;
            foreach ((array)($b['data']['data'] ?? []) as $row) {
                $t = preg_replace('/\D+/', '', (string)($row['id'] ?? '')) ?? '';
                if ($t !== '' && !isset($cands[$t])) $cands[$t] = 'from the business portfolio';
            }
        }
    }

    if (!$cands) {
        return ['ok' => false, 'waba_id' => '', 'how' => '',
                'error' => 'Meta gave no business account for this token. It will be picked up '
                         . 'from the next message a customer sends.'];
    }

    foreach ($cands as $id => $how) {
        $p = waCloudGraph('GET', $id . '/phone_numbers', ['fields' => 'id', 'limit' => 100]);
        if ($p['ok']) {
            foreach ((array)($p['data']['data'] ?? []) as $row) {
                if ((string)($row['id'] ?? '') === $c['phone_id']) {
                    return ['ok' => true, 'waba_id' => (string)$id, 'how' => $how, 'error' => ''];
                }
            }
        } elseif ($id === $seen) {
            // The listing needs whatsapp_business_management. Without it the
            // id Meta sent on its own webhook is still Meta's word for it.
            return ['ok' => true, 'waba_id' => (string)$id, 'how' => $how, 'error' => ''];
        }
    }
    return ['ok' => false, 'waba_id' => '', 'how' => '',
            'error' => 'None of the business accounts this token can see lists this phone number.'];
}

/**
 * Whether any app is subscribed to the business account.
 *
 * This is the switch that decides whether Meta calls us at all. It is not the
 * callback URL — that lives on the app — but without the subscription the
 * callback is never reached, no matter how correct it is. It is also the step
 * most often missed, because the Meta dashboard treats it as a checkbox on a
 * different page from the one where the callback is typed.
 *
 * @return array{ok:bool, error:string, subscribed:bool, apps:array<int,string>}
 */
function waCloudSubscribedApps(bool $fresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$fresh) return $cache;

    $c = waConfig();
    if ($c['provider'] !== 'cloud' || ($c['waba_id'] ?? '') === '') {
        return $cache = ['ok' => false, 'subscribed' => false, 'apps' => [], 'not_waba' => false,
                         'error' => 'No business account id (WABA) is set, so the subscription '
                                  . 'cannot be checked. It is on the same Meta page as the '
                                  . 'phone number id.'];
    }

    $r = waCloudGraph('GET', $c['waba_id'] . '/subscribed_apps');
    if (!$r['ok']) {
        // not_waba: the id saved is not a business account (usually the phone
        // number id copied from beside it). connect.php finds the right one.
        return $cache = ['ok' => false, 'subscribed' => false, 'apps' => [], 'error' => $r['error'],
                         'not_waba' => waCloudNotAWaba($r)];
    }

    $apps = [];
    foreach ((array)($r['data']['data'] ?? []) as $row) {
        $name = trim((string)($row['whatsapp_business_api_data']['name'] ?? ''));
        $id   = trim((string)($row['whatsapp_business_api_data']['id'] ?? ''));
        if ($name === '' && $id === '') continue;
        $apps[] = $name !== '' ? $name : ('App ' . $id);
    }

    return $cache = ['ok' => true, 'error' => '', 'subscribed' => $apps !== [], 'apps' => $apps, 'not_waba' => false];
}

/**
 * Subscribe this app to the business account, so Meta starts calling us.
 *
 * One request, and it is the whole of the step people are sent to the Meta
 * dashboard to perform by hand.
 */
function waCloudSubscribeApp(): array
{
    $c = waConfig();
    if ($c['provider'] !== 'cloud')      return ['ok' => false, 'error' => 'Not using the official API.'];
    if (($c['waba_id'] ?? '') === '')    return ['ok' => false, 'error' => 'Set the business account id (WABA) first.'];

    $r = waCloudGraph('POST', $c['waba_id'] . '/subscribed_apps');
    if (!$r['ok']) {
        $code = (int)($r['data']['error']['code'] ?? 0);
        if ($code === 200 || $code === 10 || $r['code'] === 403) {
            return ['ok' => false, 'error' => 'Meta refused: this token may not manage the business '
                                            . 'account. A system-user token with the '
                                            . 'whatsapp_business_management permission can do it.'];
        }
        return ['ok' => false, 'error' => $r['error']];
    }
    if (empty($r['data']['success'])) {
        return ['ok' => false, 'error' => 'Meta did not confirm the subscription.'];
    }
    waCloudSubscribedApps(true);   // so the page redraws from the truth
    return ['ok' => true, 'error' => ''];
}

/**
 * What the provider has been told to call, and whether it matches us.
 *
 * "Connected but nothing arrives" is the commonest WhatsApp fault there is, and
 * it looks identical to a working connection from every screen that only asks
 * whether the phone is linked. The phone being linked is what lets us SEND.
 * Receiving is a separate setting on the provider's side, pointing at a URL on
 * this server, and nothing on this server can see it unless it asks.
 *
 * For the official API the callback address itself genuinely cannot be read
 * back -- Meta keeps it against the app. That used to be the end of the
 * answer, and the panel said so, which was true and useless: it reported
 * "messages are NOT reaching this system" forever, whether they were or not.
 *
 * So ask the three questions that can be answered instead, which between them
 * cover every way receiving fails:
 *
 *   · Is an app subscribed to the business account? Meta delivers nothing at
 *     all otherwise. This is readable, and it is the usual culprit.
 *   · Has Meta ever completed the verification handshake against our address?
 *     The webhook writes that down the moment it happens.
 *   · Has Meta called us since? The webhook writes that down too, which makes
 *     it the only piece of ground truth on the page.
 *
 * @return array{known:bool, url:string, token_set:bool, incoming:bool, error:string,
 *                cloud:bool, subscribed:bool, apps:array<int,string>,
 *                verified_at:string, last_callback_at:string}
 */
function waDriverWebhook(): array
{
    $none = ['known' => false, 'url' => '', 'token_set' => false, 'incoming' => false,
             'error' => '', 'cloud' => false, 'subscribed' => false, 'apps' => [],
             'verified_at' => '', 'last_callback_at' => ''];
    if (!waConfigured()) return $none;

    if (waProvider() === 'cloud') {
        $subs     = waCloudSubscribedApps();
        $verified = trim((string)getSetting('wa_cloud_verified_at', ''));
        $called   = trim((string)getSetting('wa_last_callback_at', ''));

        return [
            // Meta answered, so the state below is a reading rather than a shrug.
            'known'            => $subs['ok'],
            // Not readable by design, and nothing here pretends otherwise.
            'url'              => '',
            // The handshake standing in for "the address is ours and proved it".
            'token_set'        => $verified !== '',
            // The subscription is what "incoming is switched on" means here.
            'incoming'         => $subs['subscribed'],
            'error'            => $subs['ok'] ? '' : $subs['error'],
            'not_waba'         => !empty($subs['not_waba']),
            'cloud'            => true,
            'subscribed'       => $subs['subscribed'],
            'apps'             => $subs['apps'],
            'verified_at'      => $verified,
            'last_callback_at' => $called,
        ];
    }

    $r = waGreenSettings();
    // array_merge, not +. The + operator keeps the LEFT value where a key
    // exists in both, so $none's empty error silently replaced the real one
    // and the panel reported "the provider would not say" for every fault.
    if (!$r['ok']) return array_merge($none, ['error' => $r['error']]);

    return array_merge($none, [
        'known'     => true,
        'url'       => (string)($r['data']['webhookUrl'] ?? ''),
        'token_set' => trim((string)($r['data']['webhookUrlToken'] ?? '')) !== '',
        'incoming'  => in_array(strtolower((string)($r['data']['incomingWebhook'] ?? '')), ['yes', 'on'], true),
        'error'     => '',
    ]);
}

/**
 * Point the provider back at this system.
 *
 * The secret travels as the provider's own webhook token, which it sends as an
 * Authorization header, rather than being glued onto the URL. Same protection,
 * and the address stays something a person can read back over the phone.
 */
function waDriverSetWebhook(string $url, string $token): array
{
    if (!waConfigured()) return ['ok' => false, 'error' => 'WhatsApp is not connected.'];

    if (waProvider() === 'cloud') {
        return ['ok' => false, 'error' => 'The callback for the official API is set in the Meta '
                                        . 'app dashboard, not from here.'];
    }

    $r = waHttp('POST', waGreenUrl('setSettings'), [
        'json' => [
            'webhookUrl'            => $url,
            'webhookUrlToken'       => $token,
            // Without these the provider accepts the URL and calls it for
            // nothing, which looks configured and behaves exactly like broken.
            'incomingWebhook'       => 'yes',
            'outgoingMessageWebhook'=> 'yes',
            'stateWebhook'          => 'yes',
        ],
        'timeout' => 30,
    ]);
    return ['ok' => $r['ok'], 'error' => $r['error']];
}
/** Drop the link so a different phone can be scanned. */
function waDriverLogout(): array
{
    if (waProvider() === 'cloud') {
        return ['ok' => false, 'error' => 'The official API has no link to drop — '
                                        . 'the number is verified with Meta, not scanned.'];
    }
    $r = waHttp('GET', waGreenUrl('logout'));
    // The cached settings are now stale by definition.
    if ($r['ok']) waGreenSettings(true);
    return ['ok' => $r['ok'], 'error' => $r['error']];
}

// ── Sending ──────────────────────────────────────────────────────────────────

/**
 * @return array{ok:bool, id:string, error:string}
 */
/** Whether a refusal is about the access token's permissions rather than the message. */
function waIsAuthError(string $e): bool
{
    $e = strtolower($e);
    return str_contains($e, 'authorization error')
        || str_contains($e, 'granular permission')
        || str_contains($e, '(#10)')
        || str_contains($e, '(#200)')
        || str_contains($e, 'not allowed to send for this whatsapp account');
}

/**
 * Whether sending is stopped by the access token: the most recent message out
 * was refused for the token's permissions, since the token was last saved.
 * Clears by itself once a new token is saved or a message goes through.
 *
 * @return array{n:int, last:string, said:string}|null
 */
function waAuthTrouble(): ?array
{
    static $memo = false;
    if ($memo !== false) return $memo;
    try {
        $db  = getDB();
        $row = $db->query("SELECT status, error, sent_at FROM wa_messages
                            WHERE direction = 'out' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if (!$row || ($row['status'] ?? '') !== 'failed' || !waIsAuthError((string)$row['error'])) return $memo = null;
        $saved = trim((string)getSetting('wa_cloud_token_saved_at', ''));
        if ($saved !== '' && $saved > (string)$row['sent_at']) return $memo = null;
        $n = (int)$db->query("SELECT COUNT(*) FROM wa_messages
                               WHERE direction = 'out' AND status = 'failed'
                                 AND sent_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
                                 AND (error LIKE '%Authorization Error%' OR error LIKE '%granular permission%'
                                      OR error LIKE '%(#10)%' OR error LIKE '%(#200)%'
                                      OR error LIKE '%not allowed to send for this WhatsApp account%')")->fetchColumn();
        return $memo = ['n' => max(1, $n), 'last' => (string)$row['sent_at'], 'said' => (string)$row['error']];
    } catch (\Throwable $e) {
        return $memo = null;
    }
}

/**
 * What Meta's refusal means, in a sentence someone can act on.
 *
 * The one that will come up most is 131047. The official API only carries a
 * free-form message to somebody who has written within the last 24 hours;
 * outside that it takes only a template Meta approved in advance. Every
 * message this system sends by itself is addressed to somebody who has not
 * necessarily written at all, so that limit is not an edge case here -- it is
 * the normal case, and it is worth naming rather than leaving a number in the
 * thread.
 *
 * Anything not listed keeps Meta's own wording. A house message in place of
 * the real one is how a fault that nobody has seen before becomes impossible
 * to look up.
 */
function waCloudSendError(array $r): string
{
    $code = (int)($r['data']['error']['code'] ?? 0);
    $said = trim((string)($r['data']['error']['message'] ?? $r['error']));
    if ($code === 0 && waIsAuthError($said)) $code = 10;

    switch ($code) {
        case 3:
        case 10:
        case 200:
            // The token itself works but has not been given this WhatsApp
            // account: "(#10) You do not have WhatsApp granular permission for
            // sending messages on behalf of this WhatsApp Business Account", or
            // Meta's shorter "Authorization Error". Not the display name, not
            // the message: nothing will send until the token is replaced.
            return 'The access token is not allowed to send for this WhatsApp account. In Meta Business '
                 . 'Settings → Users → System users, give the system user the WhatsApp account (full control) '
                 . 'and the app, generate a new token for the app with whatsapp_business_messaging and '
                 . 'whatsapp_business_management ticked, and paste it under WhatsApp Setup.'
                 . ($said !== '' ? ' Meta said: ' . $said : '');
        case 131047:
            return 'WhatsApp will not deliver this: the customer has not written in the '
                 . 'last 24 hours, and outside that window the official API carries only '
                 . 'a message template approved by Meta in advance. Either wait for them '
                 . 'to reply, or send this as an approved template.';
        case 131026:
            return 'That number cannot receive WhatsApp from this account. Usually it is '
                 . 'not a WhatsApp number at all, or it is a landline that was typed in '
                 . 'by mistake.';
        case 132000:
        case 132001:
        case 132005:
            return 'That message template is not usable: it does not exist under this '
                 . 'business account, has not been approved yet, or was sent with the '
                 . 'wrong number of filled-in values. ' . ($said !== '' ? $said : '');
        case 133010:
            return 'This phone number is not registered with the official API yet. Finish '
                 . 'verifying it in the Meta dashboard before sending.';
        case 190:
            return 'Meta has stopped accepting the access token. A token taken from the '
                 . 'API setup page lasts 24 hours; connecting properly needs a permanent '
                 . 'system-user token, set under WhatsApp Setup.';
        case 131037:
            // The one error on this list that is not about the message, the
            // number, or the token. The account is in perfect order and Meta
            // still refuses every send, because the name customers would see
            // has never been approved. Nothing in this system can change it,
            // and no amount of retrying will, so say where the switch is.
            return 'Meta will not let this number send until its display name is approved '
                 . '(error 131037). It is a one-off step on Meta\'s side, not a fault in the '
                 . 'message: an administrator submits the name under WhatsApp → Connection → '
                 . 'Sending, and once Meta approves it (usually within two working days) '
                 . 'presses Re-register there. Messages refused meanwhile can be sent again '
                 . 'in one go afterwards.';
        case 131031:
            return 'Meta has restricted this WhatsApp business account, so nothing will '
                 . 'send to anybody. Open WhatsApp Manager → Account overview; the '
                 . 'reason and the appeal are there.';
        case 131042:
            return 'Meta is refusing to bill this account: the business has no working '
                 . 'payment method. Add or fix the card in WhatsApp Manager → '
                 . 'Billing and payments, then send again.';
        case 80007:
        case 130429:
            return 'Meta is rate limiting this account. The message was not sent; try '
                 . 'again shortly.';
    }

    return $said !== '' ? $said : 'WhatsApp refused the message and gave no reason.';
}

function waDriverSendText(string $chatId, string $text): array
{
    if (!waConfigured()) return ['ok' => false, 'id' => '', 'error' => 'WhatsApp is not connected.'];
    if (trim($text) === '') return ['ok' => false, 'id' => '', 'error' => 'There is nothing to send.'];

    if (waProvider() === 'cloud') {
        $c = waConfig();
        $r = waHttp('POST', 'https://graph.facebook.com/v21.0/' . $c['phone_id'] . '/messages', [
            'headers' => ['Authorization: Bearer ' . $c['token']],
            'json'    => ['messaging_product' => 'whatsapp', 'to' => $chatId,
                          'type' => 'text', 'text' => ['preview_url' => true, 'body' => $text]],
        ]);
        if (!$r['ok']) return ['ok' => false, 'id' => '', 'error' => waCloudSendError($r)];

        // Same rule as the bridge: an acceptance carrying no message id is not a
        // send, and recording it as one puts a tick against a message that never
        // existed.
        $id = (string)($r['data']['messages'][0]['id'] ?? '');
        if ($id === '') {
            return ['ok' => false, 'id' => '',
                    'error' => 'Meta accepted the request but returned no message id, '
                             . 'so there is no evidence it was sent.'];
        }
        return ['ok' => true, 'error' => '', 'id' => $id];
    }

    $r  = waHttp('POST', waGreenUrl('sendMessage'), [
        'json' => ['chatId' => $chatId, 'message' => $text],
    ]);
    $id = (string)($r['data']['idMessage'] ?? '');

    // A 200 carrying no message id is the provider accepting the request and
    // doing nothing with it — which was being recorded as a successful send, so
    // the message showed a tick, sat in the thread, and had never existed. An
    // id is the only evidence it was really taken.
    if ($r['ok'] && $id === '') {
        return ['ok' => false, 'id' => '',
                'error' => waSendFailureReason($chatId, 'the provider accepted the request but '
                                                      . 'returned no message id', $r['code'])];
    }
    if (!$r['ok']) {
        return ['ok' => false, 'id' => '',
                'error' => waSendFailureReason($chatId, $r['error'], $r['code'])];
    }
    return ['ok' => true, 'error' => '', 'id' => $id];
}

/**
 * Send a file the customer can keep.
 *
 * Takes a path on this server, never a URL. Handing the provider a link to the
 * document would mean publishing a customer's invoice at an address anybody who
 * guessed it could read; uploading the bytes costs a little bandwidth and leaks
 * nothing.
 */
function waDriverSendFile(string $chatId, string $path, string $fileName, string $caption = ''): array
{
    if (!waConfigured())   return ['ok' => false, 'id' => '', 'error' => 'WhatsApp is not connected.'];
    if (!is_readable($path)) return ['ok' => false, 'id' => '', 'error' => 'That file could not be read.'];

    $size = filesize($path) ?: 0;
    $max  = 16 * 1024 * 1024;   // WhatsApp refuses documents above roughly this
    if ($size > $max) {
        return ['ok' => false, 'id' => '',
                'error' => 'That file is ' . round($size / 1048576, 1) . ' MB. WhatsApp will not '
                         . 'carry anything over 16 MB — send a link instead.'];
    }

    $mime = waMimeOf($path);

    if (waProvider() === 'cloud') {
        $c = waConfig();
        // Two steps on the official API: the bytes are uploaded, then the media
        // id that comes back is what actually gets sent.
        $up = waHttp('POST', 'https://graph.facebook.com/v21.0/' . $c['phone_id'] . '/media', [
            'headers'   => ['Authorization: Bearer ' . $c['token']],
            'multipart' => ['messaging_product' => 'whatsapp', 'type' => $mime,
                            'file' => new CURLFile($path, $mime, $fileName)],
            'timeout'   => 60,
        ]);
        if (!$up['ok']) return ['ok' => false, 'id' => '', 'error' => $up['error']];
        $mediaId = (string)($up['data']['id'] ?? '');
        if ($mediaId === '') return ['ok' => false, 'id' => '', 'error' => 'The upload returned no media id.'];

        $r = waHttp('POST', 'https://graph.facebook.com/v21.0/' . $c['phone_id'] . '/messages', [
            'headers' => ['Authorization: Bearer ' . $c['token']],
            'json'    => ['messaging_product' => 'whatsapp', 'to' => $chatId, 'type' => 'document',
                          'document' => array_filter(['id' => $mediaId, 'filename' => $fileName,
                                                      'caption' => $caption])],
            'timeout' => 60,
        ]);
        if (!$r['ok']) return ['ok' => false, 'id' => '', 'error' => waCloudSendError($r)];

        // Same rule as the bridge: an acceptance carrying no message id is not a
        // send, and recording it as one puts a tick against a message that never
        // existed.
        $id = (string)($r['data']['messages'][0]['id'] ?? '');
        if ($id === '') {
            return ['ok' => false, 'id' => '',
                    'error' => 'Meta accepted the request but returned no message id, '
                             . 'so there is no evidence it was sent.'];
        }
        return ['ok' => true, 'error' => '', 'id' => $id];
    }

    $r = waHttp('POST', waGreenUrl('sendFileByUpload'), [
        'multipart' => array_filter([
            'chatId'   => $chatId,
            'fileName' => $fileName,
            'caption'  => $caption,
            'file'     => new CURLFile($path, $mime, $fileName),
        ], fn($v) => $v !== ''),
        'timeout'   => 120,   // a 10 MB brochure on a Kenyan uplink is not quick
    ]);
    $id = (string)($r['data']['idMessage'] ?? '');
    if ($r['ok'] && $id === '') {
        return ['ok' => false, 'id' => '',
                'error' => waSendFailureReason($chatId, 'the provider accepted the file but '
                                                      . 'returned no message id', $r['code'])];
    }
    if (!$r['ok']) {
        return ['ok' => false, 'id' => '',
                'error' => waSendFailureReason($chatId, $r['error'], $r['code'])];
    }
    return ['ok' => true, 'error' => '', 'id' => $id];
}

/** The type of a file, without trusting whatever the browser claimed it was. */
function waMimeOf(string $path): string
{
    if (function_exists('finfo_open')) {
        $fi = finfo_open(FILEINFO_MIME_TYPE);
        if ($fi) {
            $m = finfo_file($fi, $path);
            finfo_close($fi);
            if (is_string($m) && $m !== '') return $m;
        }
    }
    return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
        'pdf'          => 'application/pdf',
        'jpg', 'jpeg'  => 'image/jpeg',
        'png'          => 'image/png',
        'webp'         => 'image/webp',
        'doc'          => 'application/msword',
        'docx'         => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls'          => 'application/vnd.ms-excel',
        'xlsx'         => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'mp4'          => 'video/mp4',
        default        => 'application/octet-stream',
    };
}

// ── History ──────────────────────────────────────────────────────────────────

/**
 * The chats the linked phone already knows about.
 *
 * The yard did not start using WhatsApp the day this system was connected. Years
 * of conversation sit on that phone, and a shared inbox that begins at zero is
 * one nobody trusts — the first thing anyone does is check whether the thread
 * they remember is in it.
 *
 * @return array<int,array{chat_id:string,name:string}>
 */
function waDriverChats(): array
{
    if (!waConfigured() || waProvider() === 'cloud') return [];

    $r = waHttp('GET', waGreenUrl('getChats'), ['timeout' => 60]);
    if (!$r['ok'] || !is_array($r['data'])) return [];

    $out = [];
    foreach ($r['data'] as $c) {
        $id = (string)($c['id'] ?? '');
        // People only, as everywhere else: groups are not client conversations.
        if ($id === '' || !str_ends_with($id, '@c.us')) continue;
        $out[] = ['chat_id' => $id, 'name' => trim((string)($c['name'] ?? ''))];
    }
    return $out;
}

/**
 * One chat's past messages, in the same shape the webhook produces.
 *
 * The history endpoint does NOT return what the webhook returns — the fields sit
 * at the top level instead of nested, and direction is a word rather than being
 * implied. Normalising here means waRecordInbound() and everything downstream
 * cannot tell the difference between a message that arrived live and one that
 * was pulled in afterwards, which is the point.
 *
 * @return array<int,array>  oldest first
 */
function waDriverHistory(string $chatId, int $count = 100): array
{
    if (!waConfigured() || waProvider() === 'cloud') return [];

    $r = waHttp('POST', waGreenUrl('getChatHistory'), [
        'json'    => ['chatId' => $chatId, 'count' => max(1, min(1000, $count))],
        'timeout' => 90,
    ]);
    if (!$r['ok'] || !is_array($r['data'])) return [];

    $out = [];
    foreach ($r['data'] as $m) {
        if (!is_array($m)) continue;
        $type = (string)($m['typeMessage'] ?? '');
        $kind = 'text';
        $body = '';
        $file = null;

        if ($type === 'textMessage' || $type === 'extendedTextMessage' || $type === 'quotedMessage') {
            // The provider puts the words in a different place depending on the
            // kind of message and on which endpoint returned it — history uses
            // extendedTextMessage, the webhook uses extendedTextMessageData, and
            // a reply to a message uses the quoted form. Reading only the first
            // of those filed a customer's reply as an empty line.
            $body = (string)(
                   $m['textMessage']
                ?? $m['extendedTextMessage']['text']
                ?? $m['extendedTextMessageData']['text']
                ?? $m['quotedMessage']['textMessage']
                ?? ''
            );
        } elseif (in_array($type, ['imageMessage','documentMessage','videoMessage','audioMessage'], true)) {
            $kind = match ($type) {
                'imageMessage'    => 'image',
                'documentMessage' => 'document',
                'videoMessage'    => 'video',
                default           => 'audio',
            };
            $body = (string)($m['caption'] ?? '');
            $file = ['url' => (string)($m['downloadUrl'] ?? ''), 'name' => (string)($m['fileName'] ?? '')];
        } else {
            $kind = 'other';
            $body = '[' . ($type ?: 'unsupported message') . ']';
        }

        $out[] = [
            'chat_id'    => $chatId,
            'phone'      => waChatPhone($chatId),
            'name'       => trim((string)($m['senderName'] ?? '')),
            'message_id' => (string)($m['idMessage'] ?? ''),
            'direction'  => ((string)($m['type'] ?? 'incoming')) === 'outgoing' ? 'out' : 'in',
            'type'       => $kind,
            'body'       => $body,
            'file'       => $file,
            'at'         => (int)($m['timestamp'] ?? time()),
        ];
    }

    // Oldest first, so a thread reads the way a conversation happened.
    usort($out, fn($a, $b) => $a['at'] <=> $b['at']);
    return $out;
}
// ── Receiving ────────────────────────────────────────────────────────────────

/**
 * One shape for an arriving message, whichever provider delivered it.
 *
 * @return array|null  null when the payload is something we do not act on —
 *                     a delivery receipt, a status ping, another instance's traffic
 */
function waDriverInbound(array $p): ?array
{
    return waProvider() === 'cloud' ? waInboundCloud($p) : waInboundGreen($p);
}

function waInboundGreen(array $p): ?array
{
    if (($p['typeWebhook'] ?? '') !== 'incomingMessageReceived') return null;

    $chatId = (string)($p['senderData']['chatId'] ?? '');
    // Group traffic is deliberately ignored. The yard's number sits in supplier
    // and family groups, and pulling those into a client inbox is both noise and
    // a privacy problem.
    if ($chatId === '' || !str_ends_with($chatId, '@c.us')) return null;

    $m    = $p['messageData'] ?? [];
    $type = (string)($m['typeMessage'] ?? '');
    $body = '';
    $kind = 'text';
    $file = null;

    if ($type === 'textMessage') {
        $body = (string)($m['textMessageData']['textMessage'] ?? '');
    } elseif ($type === 'extendedTextMessage') {
        $body = (string)($m['extendedTextMessageData']['text'] ?? '');
    } elseif ($type === 'quotedMessage') {
        $body = (string)($m['extendedTextMessageData']['text'] ?? '');
    } elseif (in_array($type, ['imageMessage', 'documentMessage', 'videoMessage', 'audioMessage'], true)) {
        $fd   = $m['fileMessageData'] ?? [];
        $body = (string)($fd['caption'] ?? '');
        $kind = match ($type) {
            'imageMessage'    => 'image',
            'documentMessage' => 'document',
            'videoMessage'    => 'video',
            default           => 'audio',
        };
        $file = [
            'url'  => (string)($fd['downloadUrl'] ?? ''),
            'name' => (string)($fd['fileName'] ?? ''),
        ];
    } else {
        // Locations, contacts, polls and whatever they add next. Recorded so the
        // thread does not silently skip a turn the customer can see on their phone.
        $kind = 'other';
        $body = '[' . ($type ?: 'unsupported message') . ']';
    }

    return [
        'chat_id'    => $chatId,
        'phone'      => waChatPhone($chatId),
        'name'       => trim((string)($p['senderData']['senderName'] ?? '')),
        'message_id' => (string)($p['idMessage'] ?? ''),
        'type'       => $kind,
        'body'       => $body,
        'file'       => $file,
        'at'         => isset($p['timestamp']) ? (int)$p['timestamp'] : time(),
    ];
}

function waInboundCloud(array $p): ?array
{
    $v = $p['entry'][0]['changes'][0]['value'] ?? null;
    if (!is_array($v) || empty($v['messages'][0])) return null;

    $m    = $v['messages'][0];
    $from = (string)($m['from'] ?? '');
    if ($from === '') return null;

    $type = (string)($m['type'] ?? 'text');
    $kind = match ($type) {
        'text'                 => 'text',
        'image'                => 'image',
        'document'             => 'document',
        'video'                => 'video',
        'audio', 'voice'       => 'audio',
        default                => 'other',
    };
    $body = match ($type) {
        'text'     => (string)($m['text']['body'] ?? ''),
        'image'    => (string)($m['image']['caption'] ?? ''),
        'document' => (string)($m['document']['caption'] ?? ''),
        'video'    => (string)($m['video']['caption'] ?? ''),
        default    => '[' . $type . ']',
    };

    $file = null;
    if (isset($m[$type]['id'])) {
        $file = ['id' => (string)$m[$type]['id'],
                 'name' => (string)($m[$type]['filename'] ?? '')];
    }

    return [
        'chat_id'    => $from,
        'phone'      => waChatPhone($from),
        'name'       => trim((string)($v['contacts'][0]['profile']['name'] ?? '')),
        'message_id' => (string)($m['id'] ?? ''),
        'type'       => $kind,
        'body'       => $body,
        'file'       => $file,
        'at'         => isset($m['timestamp']) ? (int)$m['timestamp'] : time(),
    ];
}

} // function_exists('waProvider')
