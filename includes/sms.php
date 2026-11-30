<?php
/**
 * SMS — Shanfix Technology's gateway.
 *
 * This used to post to Africa's Talking. It now posts to Shanfix, which is
 * ours, which means a problem with a message is a problem somebody here can
 * actually look at rather than a ticket to a third party.
 *
 * Three things were kept deliberately:
 *
 *   · sendSms() has the same signature it always had. It is called from job
 *     completion, from a completed sale, from the settings test page and now
 *     from the sign-in code; changing the shape of it to swap a gateway would
 *     have been a poor trade.
 *   · every message is still written to sms_log, with the gateway's own
 *     answer, so "did it send" has an answer that is not a guess.
 *   · nothing throws. A gateway that is down must never take down the page
 *     that was doing something more important.
 *
 * And one thing was added: if Shanfix has not been set up yet but Africa's
 * Talking still has credentials on file, the old gateway is used and a line is
 * written to the error log. That is not a second provider to maintain — it is
 * a ramp, so that deploying this change does not stop today's notifications
 * dead in the half hour before somebody types the new API key in. Once Shanfix
 * has credentials, Africa's Talking is never called again.
 *
 * The call centre keeps its own Africa's Talking credentials for voice. They
 * are the same two settings keys, and nothing here removes them.
 */

/** The endpoint, overridable so a change of host is not a code change. */
function shanfixBase(): string
{
    $url = trim(getSetting('shanfix_base_url', 'https://sms.shanfixtechnology.com'));
    return rtrim($url !== '' ? $url : 'https://sms.shanfixtechnology.com', '/');
}

/** Whether Shanfix is configured. */
function shanfixConfigured(): bool
{
    return getSetting('shanfix_client_id', '') !== '' && getSetting('shanfix_api_key', '') !== '';
}

/** A Kenyan number however it was written, as E.164 — or '' if it is not one. */
function smsNormalizePhone(string $raw): string
{
    $d = preg_replace('/[^\d+]/', '', $raw);
    if ($d === '') return '';
    if (str_starts_with($d, '+')) $d = substr($d, 1);
    if (str_starts_with($d, '0')) {
        $d = '254' . substr($d, 1);
    } elseif (strlen($d) === 9 && ($d[0] === '7' || $d[0] === '1')) {
        $d = '254' . $d;
    }
    return preg_match('/^\d{9,15}$/', $d) ? '+' . $d : '';
}

/**
 * @param  string $phone   any way a Kenyan number gets written
 * @param  string $message the text
 * @param  string $refType what this is about — 'job', 'sale', 'otp', 'test'
 * @param  int    $refId   the record it is about
 * @return array{ok:bool, error:string, gateway?:string, remaining?:string}
 */
function sendSms(string $phone, string $message, string $refType = '', int $refId = 0): array
{
    $to = smsNormalizePhone($phone);
    if ($to === '') return ['ok' => false, 'error' => 'That is not a usable phone number.'];
    if (trim($message) === '') return ['ok' => false, 'error' => 'There is nothing to send.'];

    if (!shanfixConfigured()) {
        // The ramp described above. Once Shanfix is configured this is dead.
        if (getSetting('at_api_key', '') !== '' && getSetting('at_username', '') !== '') {
            error_log('sendSms: Shanfix is not configured yet; falling back to Africa\'s Talking. '
                    . 'Set the Shanfix credentials under Settings → Messaging.');
            return _sendSmsAfricasTalking($to, $message, $refType, $refId);
        }
        return ['ok' => false, 'error' => 'SMS is not configured. An administrator can set it up '
                                        . 'under Settings → Messaging.'];
    }

    $sender = trim(getSetting('shanfix_sender_id', ''));
    $fields = ['to' => $to, 'message' => $message];
    if ($sender !== '') $fields['sender_id'] = $sender;

    try {
        $ch = curl_init(shanfixBase() . '/api/v1/sendsms.php');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => json_encode($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 20,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'Accept: application/json',
                // Credentials go in headers, never in the query string: a URL
                // ends up in access logs and in browser history.
                'X-Client-Id: ' . getSetting('shanfix_client_id', ''),
                'X-Api-Key: '   . getSetting('shanfix_api_key', ''),
            ],
        ]);
        $raw  = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($err !== '') {
            _logSms('sms', $to, $message, $refType, $refId, 'failed', 'cURL: ' . $err);
            return ['ok' => false, 'error' => 'The message could not be sent.', 'gateway' => 'shanfix'];
        }

        $data = json_decode((string)$raw, true);
        $ok   = is_array($data) && !empty($data['success']);
        // The gateway's own words when it refuses — "insufficient units", "no
        // approved sender ID" — because those are the two things that actually
        // go wrong and both are fixed on the Shanfix side, not here.
        $why  = is_array($data) ? (string)($data['error'] ?? '') : 'Unexpected reply (HTTP ' . $code . ')';

        _logSms('sms', $to, $message, $refType, $refId, $ok ? 'sent' : 'failed',
                substr((string)$raw, 0, 500));

        return ['ok' => $ok,
                'error' => $ok ? '' : ($why !== '' ? $why : 'The message was refused.'),
                'gateway' => 'shanfix',
                'remaining' => is_array($data) ? (string)($data['remaining_units'] ?? '') : ''];
    } catch (\Throwable $e) {
        _logSms('sms', $to, $message, $refType, $refId, 'failed', $e->getMessage());
        return ['ok' => false, 'error' => 'The message could not be sent.', 'gateway' => 'shanfix'];
    }
}

/** What Shanfix says is left on the account. */
function shanfixBalance(): array
{
    if (!shanfixConfigured()) return ['ok' => false, 'error' => 'Shanfix is not configured.'];
    try {
        $ch = curl_init(shanfixBase() . '/api/v1/balance.php');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => '{}',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/json',
                'X-Client-Id: ' . getSetting('shanfix_client_id', ''),
                'X-Api-Key: '   . getSetting('shanfix_api_key', ''),
            ],
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);
        if ($err !== '') return ['ok' => false, 'error' => 'Could not reach Shanfix.'];
        $d = json_decode((string)$raw, true);
        if (!is_array($d) || empty($d['success'])) {
            return ['ok' => false, 'error' => (string)($d['error'] ?? 'Shanfix refused the request.')];
        }
        return ['ok' => true, 'error' => '', 'units' => (float)($d['sms_units'] ?? 0),
                'client_name' => (string)($d['client_name'] ?? '')];
    } catch (\Throwable $e) {
        return ['ok' => false, 'error' => 'Could not reach Shanfix.'];
    }
}

/** Whether there is any point offering to send. */
function smsEnabled(): bool
{
    return shanfixConfigured()
        || (getSetting('at_api_key', '') !== '' && getSetting('at_username', '') !== '');
}

/**
 * The old gateway, kept only for the window between this deploying and the
 * Shanfix credentials being entered. Nothing calls it once they are.
 */
function _sendSmsAfricasTalking(string $to, string $message, string $refType, int $refId): array
{
    $apiKey   = getSetting('at_api_key', '');
    $username = getSetting('at_username', '');
    $senderId = getSetting('at_sender_id', '');

    $fields = ['username' => $username, 'to' => $to, 'message' => $message];
    if ($senderId) $fields['from'] = $senderId;

    try {
        $ch = curl_init('https://api.africastalking.com/version1/messaging');
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($fields),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 15,
            CURLOPT_HTTPHEADER     => ['apiKey: ' . $apiKey, 'Accept: application/json'],
        ]);
        $raw = curl_exec($ch);
        $err = curl_error($ch);
        curl_close($ch);

        if ($err !== '') {
            _logSms('sms', $to, $message, $refType, $refId, 'failed', "cURL: $err");
            return ['ok' => false, 'error' => 'The message could not be sent.', 'gateway' => 'at'];
        }

        $data      = json_decode((string)$raw, true);
        $recipient = $data['SMSMessageData']['Recipients'][0] ?? null;
        $ok        = $recipient && in_array($recipient['status'] ?? '', ['Success', 'MessageSent'], true);

        _logSms('sms', $to, $message, $refType, $refId, $ok ? 'sent' : 'failed', substr((string)$raw, 0, 500));

        return ['ok' => $ok, 'gateway' => 'at',
                'error' => $ok ? '' : (string)($recipient['status'] ?? 'Unknown error')];
    } catch (\Throwable $e) {
        _logSms('sms', $to, $message, $refType, $refId, 'failed', $e->getMessage());
        return ['ok' => false, 'error' => 'The message could not be sent.', 'gateway' => 'at'];
    }
}

function _logSms(string $channel, string $phone, string $message, string $refType, int $refId, string $status, string $response): void {
    try {
        $db = getDB();
        $db->exec("CREATE TABLE IF NOT EXISTS sms_log (
            id         INT AUTO_INCREMENT PRIMARY KEY,
            channel    VARCHAR(20) DEFAULT 'sms',
            phone      VARCHAR(30) NOT NULL,
            message    TEXT,
            ref_type   VARCHAR(50),
            ref_id     INT DEFAULT 0,
            status     VARCHAR(20) DEFAULT 'sent',
            response   TEXT,
            created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_ref (ref_type, ref_id),
            INDEX idx_created (created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        // A sign-in code is not kept in the clear in a table half the office
        // can read. That it was sent, to whom and whether it arrived is the
        // part worth having; the six digits are not.
        if ($refType === 'otp') {
            $message  = '[sign-in code]';
            $response = preg_replace('/\b\d{4,8}\b/', '••••', $response);
        }
        $db->prepare(
            "INSERT INTO sms_log (channel, phone, message, ref_type, ref_id, status, response) VALUES (?,?,?,?,?,?,?)"
        )->execute([$channel, $phone, $message, $refType, $refId, $status, $response]);
    } catch (\Throwable $_) {}
}
