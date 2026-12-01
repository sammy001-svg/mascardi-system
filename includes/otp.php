<?php
/**
 * One-time codes at the door.
 *
 * A password is something a person knows, and knowing it is the only thing it
 * proves. Everything in this file exists to add a second proof: that whoever
 * typed the password is also holding something — an inbox, a SIM, a WhatsApp
 * account — that the real owner holds.
 *
 * The shape follows includes/staff_auth.php deliberately, because that file
 * already got the awkward parts right and a second way of doing the same thing
 * is a second thing to get wrong:
 *
 *   · the code is stored hashed, never in the clear, so the table is worth
 *     nothing to anybody who reads it;
 *   · expiry is decided by the database. PHP here runs on UTC and MySQL on
 *     EAT, so comparing a stored timestamp against time() in PHP would quietly
 *     grant every code three extra hours;
 *   · tries are counted and the row is spent when they run out, so a six-digit
 *     code cannot be walked through a million guesses;
 *   · nothing says whether an account exists.
 *
 * A code goes to every channel that is switched on and every destination on
 * file at once, rather than to one chosen channel. A yard where the internet
 * is out but the phones work, or the other way round, is a normal Tuesday;
 * sending three ways and accepting whichever arrives is the difference between
 * a second factor and a second obstacle.
 */

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/mailer.php';

const OTP_TTL_MINUTES = 10;
const OTP_MAX_TRIES   = 5;
const OTP_LENGTH      = 6;
/** The shortest gap between one code and the next for the same account. */
const OTP_RESEND_SECONDS = 45;

/* ── Schema ──────────────────────────────────────────────────────────────── */

/** Added on first use, the way the rest of this codebase adds things. */
function otpSchema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS otp_codes (
            id           INT AUTO_INCREMENT PRIMARY KEY,
            subject_type ENUM('user','client') NOT NULL,
            subject_id   INT NOT NULL,
            code_hash    VARCHAR(255) NOT NULL,
            expires_at   TIMESTAMP NOT NULL,
            tries        INT NOT NULL DEFAULT 0,
            sent_to      VARCHAR(500) NULL,
            channels     VARCHAR(100) NULL,
            requested_ip VARCHAR(45) NULL,
            created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_subject (subject_type, subject_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (\Throwable $e) { error_log('otpSchema codes: ' . $e->getMessage()); }

    try {
        $db->exec("CREATE TABLE IF NOT EXISTS otp_destinations (
            id           INT AUTO_INCREMENT PRIMARY KEY,
            kind         ENUM('email','phone') NOT NULL,
            value        VARCHAR(190) NOT NULL,
            label        VARCHAR(120) NULL,
            scope        ENUM('admins','user','client') NOT NULL DEFAULT 'admins',
            subject_id   INT NULL,
            active       TINYINT(1) NOT NULL DEFAULT 1,
            created_by   INT NULL,
            created_at   TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uk_dest (kind, value, scope, subject_id),
            KEY idx_scope (scope, subject_id, active)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (\Throwable $e) { error_log('otpSchema destinations: ' . $e->getMessage()); }
}

/* ── Switches ────────────────────────────────────────────────────────────── */

/**
 * Whether the door asks for a code at all.
 *
 * Off until somebody turns it on, and deliberately so: switching this on in a
 * deployment, before anybody has checked that a code can actually be
 * delivered, locks every single person out of the system at once.
 */
function otpEnabled(): bool
{
    return getSetting('otp_enabled', '0') === '1';
}

/** Whether staff / customers are asked. Both on once the master switch is. */
function otpRequiredFor(string $subjectType): bool
{
    if (!otpEnabled()) return false;
    return $subjectType === 'client'
        ? getSetting('otp_for_clients', '1') === '1'
        : getSetting('otp_for_staff', '1') === '1';
}

/** The channels switched on, in the order they are tried. */
function otpChannels(): array
{
    $on = [];
    if (getSetting('otp_channel_email', '1') === '1')    $on[] = 'email';
    if (getSetting('otp_channel_sms', '1') === '1')      $on[] = 'sms';
    if (getSetting('otp_channel_whatsapp', '0') === '1') $on[] = 'whatsapp';
    return $on;
}

/* ── Where a code goes ───────────────────────────────────────────────────── */

/** Enough of an address to recognise, not enough to write down. */
function otpMask(string $value, string $kind): string
{
    $value = trim($value);
    if ($value === '') return '';
    if ($kind === 'email') {
        $at = strrpos($value, '@');
        if ($at === false) return str_repeat('•', max(0, strlen($value) - 2)) . substr($value, -2);
        $name = substr($value, 0, $at);
        $rest = substr($value, $at);
        $keep = $name === '' ? '' : $name[0];
        $tail = strlen($name) > 2 ? substr($name, -1) : '';
        return $keep . str_repeat('•', max(1, strlen($name) - 2)) . $tail . $rest;
    }
    $digits = preg_replace('/\D/', '', $value);
    if (strlen($digits) <= 4) return str_repeat('•', strlen($digits));
    return substr($digits, 0, 4) . str_repeat('•', max(1, strlen($digits) - 7)) . substr($digits, -3);
}

/**
 * Every address and number a code for this account may go to: the ones on the
 * account itself, plus anything a super administrator has added.
 *
 * The extras are the point of the manager page. A director who reads mail on
 * one address and carries a phone on another number should get the code at
 * both; a shared operations mailbox means somebody is always reachable when
 * one person is on leave.
 */
function otpDestinations(PDO $db, string $subjectType, int $subjectId, array $own = []): array
{
    otpSchema($db);
    $out  = [];
    $seen = [];

    $add = function (string $kind, ?string $value, string $label) use (&$out, &$seen) {
        $value = trim((string)$value);
        if ($value === '') return;
        if ($kind === 'email') {
            if (!filter_var($value, FILTER_VALIDATE_EMAIL)) return;
            $key = 'email:' . strtolower($value);
        } else {
            $value = otpPhone($value);
            if ($value === '') return;
            $key = 'phone:' . $value;
        }
        if (isset($seen[$key])) return;
        $seen[$key] = true;
        $out[] = ['kind' => $kind, 'value' => $value, 'label' => $label,
                  'masked' => otpMask($value, $kind)];
    };

    $add('email', $own['email'] ?? null, 'the address on the account');
    $add('phone', $own['phone'] ?? null, 'the number on the account');

    try {
        $st = $db->prepare("SELECT kind, value, label FROM otp_destinations
                             WHERE active = 1
                               AND ( (scope = ? AND subject_id = ?)
                                  OR (scope = 'admins' AND ? = 1) )
                          ORDER BY id");
        $st->execute([$subjectType, $subjectId, otpIsTopAccount($db, $subjectType, $subjectId) ? 1 : 0]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $add((string)$r['kind'], (string)$r['value'], (string)($r['label'] ?: 'added by an administrator'));
        }
    } catch (\Throwable $e) { error_log('otpDestinations: ' . $e->getMessage()); }

    return $out;
}

/** Whether the "administrators" destinations apply to this account. */
function otpRoleOf(PDO $db, string $subjectType, int $subjectId): string
{
    if ($subjectType !== 'user') return '';
    try {
        $st = $db->prepare("SELECT role FROM users WHERE id = ? LIMIT 1");
        $st->execute([$subjectId]);
        return (string)$st->fetchColumn();
    } catch (\Throwable $e) { return ''; }
}

/**
 * Whether the extra destinations apply to this account.
 *
 * The super administrator, and nobody else. Everybody else is reached at the
 * email address and phone number on their own staff record and at nothing
 * else — which is the point: a code that also goes to a shared mailbox is a
 * code somebody other than the account holder can use, and that is acceptable
 * for the one account that already has every key in the building and is not
 * acceptable for a sales officer.
 *
 * This compares the role directly, which includes/auth.php warns against for
 * authority checks because admin and super_admin are the same authority
 * everywhere else in this system. That warning is about gates: a gate written
 * against 'super_admin' would match nobody on an install that only issues
 * 'admin'. This is not a gate — it decides whose codes are copied elsewhere —
 * and here the two roles must be told apart, because that is the distinction
 * being asked for. The settings page names the accounts it resolves to, so an
 * install with no super_admin shows an empty list rather than silently doing
 * nothing.
 */
function otpIsTopAccount(PDO $db, string $subjectType, int $subjectId): bool
{
    return otpRoleOf($db, $subjectType, $subjectId) === 'super_admin';
}

/**
 * Whether the setup code would open this account.
 *
 * Deliberately wider than otpIsTopAccount: this is the way back in when no
 * code can be delivered, and narrowing an escape hatch is how a company ends
 * up locked out of its own system. admin is the same authority as super_admin
 * everywhere else here, so both hold the spare key; nobody below them does.
 */
function otpIsAdminSubject(PDO $db, string $subjectType, int $subjectId): bool
{
    return in_array(otpRoleOf($db, $subjectType, $subjectId), ['super_admin', 'admin'], true);
}

/** A Kenyan number however it was written, as E.164, or '' if it is not one. */
function otpPhone(string $raw): string
{
    $d = preg_replace('/[^\d+]/', '', $raw);
    if ($d === '') return '';
    if (str_starts_with($d, '+')) $d = substr($d, 1);
    if (str_starts_with($d, '0'))   $d = '254' . substr($d, 1);
    elseif (strlen($d) === 9 && ($d[0] === '7' || $d[0] === '1')) $d = '254' . $d;
    return preg_match('/^\d{9,15}$/', $d) ? '+' . $d : '';
}

/* ── Issuing ─────────────────────────────────────────────────────────────── */

/**
 * Make a code and send it everywhere it should go.
 *
 * Returns what the waiting page needs to say: whether anything got out, the
 * masked destinations it went to, and whether the account is one the bootstrap
 * code would also open — the last so somebody setting the system up is not
 * told to wait for a message that cannot arrive yet.
 *
 * @return array{ok:bool, sent:bool, destinations:array, channels:array, error:string, bootstrap:bool}
 */
function otpIssue(PDO $db, string $subjectType, int $subjectId, string $name, array $own): array
{
    otpSchema($db);
    $ip   = $_SERVER['REMOTE_ADDR'] ?? '';
    $none = ['ok' => false, 'sent' => false, 'destinations' => [], 'channels' => [],
             'error' => '', 'bootstrap' => false];

    $bootstrap = otpBootstrapOpen($db, $subjectType, $subjectId);
    $dests     = otpDestinations($db, $subjectType, $subjectId, $own);
    $channels  = otpChannels();

    if (!$dests || !$channels) {
        // Nowhere to send it. An administrator can still get in on the
        // bootstrap code and go and fix this; anybody else is stuck, and
        // saying so plainly beats a code that never comes.
        return ['ok' => $bootstrap, 'sent' => false, 'destinations' => [], 'channels' => [],
                'bootstrap' => $bootstrap,
                'error' => $bootstrap ? '' : 'There is no way to send you a code. Ask an administrator '
                                           . 'to add an email address or phone number to your account.'];
    }

    $code = str_pad((string)random_int(0, (10 ** OTP_LENGTH) - 1), OTP_LENGTH, '0', STR_PAD_LEFT);
    $masked = array_map(static fn ($d) => $d['masked'], $dests);

    try {
        $db->prepare("INSERT INTO otp_codes
                        (subject_type, subject_id, code_hash, expires_at, tries, sent_to, channels, requested_ip)
                      VALUES (?,?,?, DATE_ADD(NOW(), INTERVAL ? MINUTE), 0, ?, ?, ?)
                      ON DUPLICATE KEY UPDATE
                        code_hash = VALUES(code_hash), expires_at = VALUES(expires_at),
                        tries = 0, sent_to = VALUES(sent_to), channels = VALUES(channels),
                        requested_ip = VALUES(requested_ip), created_at = NOW()")
           ->execute([$subjectType, $subjectId, password_hash($code, PASSWORD_DEFAULT),
                      OTP_TTL_MINUTES, substr(implode(', ', $masked), 0, 500),
                      implode(',', $channels), $ip ?: null]);
    } catch (\Throwable $e) {
        error_log('otpIssue store: ' . $e->getMessage());
        return array_merge($none, ['error' => 'The code could not be issued. Please try again.']);
    }

    $sent = otpDeliver($db, $code, $name, $dests, $channels, $subjectType, $subjectId);

    return ['ok' => true, 'sent' => $sent, 'destinations' => $masked, 'channels' => $channels,
            'error' => '', 'bootstrap' => $bootstrap];
}

/**
 * Hand the code to every channel for every destination.
 *
 * Nothing here throws. A gateway that is down must not take the sign-in page
 * down with it — the person may still have the code by another route, and the
 * one thing that must keep working is the form that accepts it.
 */
function otpDeliver(PDO $db, string $code, string $name, array $dests, array $channels,
                    string $subjectType, int $subjectId): bool
{
    $company = getSetting('company_name', 'Mascardi');
    $minutes = OTP_TTL_MINUTES;
    $any     = false;

    $plain = "{$code} is your {$company} sign-in code. It expires in {$minutes} minutes. "
           . "If you did not try to sign in, tell an administrator — somebody has your password.";

    // Pulled in here rather than at the top of the file: the WhatsApp helper
    // drags in the whole conversation layer, and the sign-in page should not
    // pay for that on every request when the channel may be switched off.
    if (in_array('sms', $channels, true))      { require_once __DIR__ . '/sms.php'; }
    if (in_array('whatsapp', $channels, true)) { require_once __DIR__ . '/whatsapp.php'; }

    foreach ($dests as $d) {
        foreach ($channels as $ch) {
            try {
                if ($ch === 'email' && $d['kind'] === 'email') {
                    $body = mailTemplate('Your sign-in code', '
                        <p>Hello ' . e($name) . ',</p>
                        <p>Use this code to finish signing in to the ' . e($company) . ' system:</p>
                        <p style="font-size:34px;font-weight:800;letter-spacing:9px;margin:24px 0;color:#0f6b5c">'
                            . e($code) . '</p>
                        <p>It is good for ' . $minutes . ' minutes, and for one sign-in.</p>
                        <p style="color:#64748b;font-size:13px">If you did not just try to sign in,
                           somebody has your password. Tell an administrator and change it.</p>');
                    $r = sendMail((string)$d['value'], $name, 'Your ' . $company . ' sign-in code',
                                  $body, 'otp', $subjectId);
                    $any = $any || !empty($r['ok']);
                } elseif ($ch === 'sms' && $d['kind'] === 'phone') {
                    $r = sendSms((string)$d['value'], $plain, 'otp', $subjectId);
                    $any = $any || !empty($r['ok']);
                } elseif ($ch === 'whatsapp' && $d['kind'] === 'phone') {
                    $r = sendWhatsApp((string)$d['value'], $plain, 'otp', $subjectId);
                    $any = $any || !empty($r['ok']);
                }
            } catch (\Throwable $e) {
                error_log('otpDeliver ' . $ch . ': ' . $e->getMessage());
            }
        }
    }

    // The code itself is never written to the log — only that one went out.
    try {
        logActivity($any ? 'create' : 'blocked', 'otp_codes', $subjectId,
            'Sign-in code for ' . $subjectType . ' #' . $subjectId
            . ($any ? ' sent via ' . implode(', ', $channels) : ' could not be sent'));
    } catch (\Throwable $_) {}

    return $any;
}

/** Whether a fresh code may be asked for yet, and how long until it may. */
function otpResendWait(PDO $db, string $subjectType, int $subjectId): int
{
    otpSchema($db);
    try {
        $st = $db->prepare("SELECT GREATEST(0, ? - TIMESTAMPDIFF(SECOND, created_at, NOW()))
                              FROM otp_codes WHERE subject_type = ? AND subject_id = ? LIMIT 1");
        $st->execute([OTP_RESEND_SECONDS, $subjectType, $subjectId]);
        return (int)$st->fetchColumn();
    } catch (\Throwable $e) { return 0; }
}

/* ── Checking ────────────────────────────────────────────────────────────── */

/**
 * The code comes back.
 *
 * A wrong code costs a try; running out of tries spends the row, so the next
 * attempt needs a new code rather than another five guesses. Both answers are
 * worded the same way whether the row is missing, expired or spent: which of
 * those it is tells an attacker how close they are.
 *
 * @return array{ok:bool, error:string, via:string}
 */
function otpCheck(PDO $db, string $subjectType, int $subjectId, string $code): array
{
    otpSchema($db);
    $code = preg_replace('/\D/', '', $code);
    $gone = ['ok' => false, 'error' => 'That code is wrong or has expired. Ask for a new one.', 'via' => ''];

    if ($code === '') return ['ok' => false, 'error' => 'Enter the code you were sent.', 'via' => ''];

    // The bootstrap code first, so an administrator setting the system up is
    // not held behind a channel that is not configured yet.
    if (otpBootstrapOpen($db, $subjectType, $subjectId) && otpBootstrapMatches($code)) {
        try {
            $db->prepare("UPDATE settings SET setting_value = ? WHERE setting_key = 'otp_bootstrap_used_at'")
               ->execute([date('Y-m-d H:i:s')]);
            $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('otp_bootstrap_used_at', ?)
                          ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")
               ->execute([date('Y-m-d H:i:s')]);
            logActivity('login', 'otp_codes', $subjectId,
                'Signed in with the setup code rather than a sent one (user #' . $subjectId . ', IP '
                . ($_SERVER['REMOTE_ADDR'] ?? '?') . '). Turn the setup code off once codes are arriving.');
        } catch (\Throwable $_) {}
        return ['ok' => true, 'error' => '', 'via' => 'bootstrap'];
    }

    try {
        $st = $db->prepare("SELECT *, (expires_at < NOW()) AS is_expired
                              FROM otp_codes WHERE subject_type = ? AND subject_id = ? LIMIT 1");
        $st->execute([$subjectType, $subjectId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        error_log('otpCheck: ' . $e->getMessage());
        return $gone;
    }

    if (!$row) return $gone;
    if ((int)$row['is_expired'] === 1 || (int)$row['tries'] >= OTP_MAX_TRIES) {
        try { $db->prepare("DELETE FROM otp_codes WHERE id = ?")->execute([(int)$row['id']]); }
        catch (\Throwable $_) {}
        return $gone;
    }

    if (!password_verify($code, (string)$row['code_hash'])) {
        try {
            $db->prepare("UPDATE otp_codes SET tries = tries + 1 WHERE id = ?")->execute([(int)$row['id']]);
        } catch (\Throwable $_) {}
        $left = OTP_MAX_TRIES - ((int)$row['tries'] + 1);
        return ['ok' => false, 'via' => '',
                'error' => $left > 0
                    ? 'That code is not right. ' . $left . ' ' . ($left === 1 ? 'try' : 'tries') . ' left.'
                    : 'That code is wrong or has expired. Ask for a new one.'];
    }

    // Spent the moment it works, so the same code cannot open a second session.
    try { $db->prepare("DELETE FROM otp_codes WHERE id = ?")->execute([(int)$row['id']]); }
    catch (\Throwable $_) {}

    return ['ok' => true, 'error' => '', 'via' => 'sent'];
}

/* ── The setup code ──────────────────────────────────────────────────────── */

/**
 * A code that is not sent anywhere, for getting in the first time.
 *
 * It exists for exactly one situation: codes are switched on, nothing has been
 * configured to deliver them yet, and somebody has to be able to reach the
 * page where that is configured. It is a key left under the mat, and it is
 * treated as one:
 *
 *   · it opens administrator accounts only — never a sales account, never a
 *     customer, so it is worth nothing without an administrator's password;
 *   · it is stored hashed, like any other secret here;
 *   · every use is written to the activity log by name, address and time;
 *   · the settings page nags, in red, for as long as it is switched on.
 *
 * It is on by default so that turning codes on cannot lock the last
 * administrator out of their own system. Turning it off is a one-click job and
 * the page says so.
 */
function otpBootstrapEnabled(): bool
{
    return getSetting('otp_bootstrap_enabled', '1') === '1' && getSetting('otp_bootstrap_hash', '') !== '';
}

/** Whether the setup code would open this particular account. */
function otpBootstrapOpen(PDO $db, string $subjectType, int $subjectId): bool
{
    return otpBootstrapEnabled() && otpIsAdminSubject($db, $subjectType, $subjectId);
}

function otpBootstrapMatches(string $code): bool
{
    $hash = getSetting('otp_bootstrap_hash', '');
    return $hash !== '' && password_verify($code, $hash);
}

/** Stores a new setup code. The clear text is shown once and never kept. */
function otpBootstrapSet(PDO $db, string $code): bool
{
    $code = preg_replace('/\D/', '', $code);
    if (strlen($code) < 4 || strlen($code) > 10) return false;
    try {
        $put = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?,?)
                             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");
        $put->execute(['otp_bootstrap_hash', password_hash($code, PASSWORD_DEFAULT)]);
        $put->execute(['otp_bootstrap_set_at', date('Y-m-d H:i:s')]);
        return true;
    } catch (\Throwable $e) {
        error_log('otpBootstrapSet: ' . $e->getMessage());
        return false;
    }
}

/* ── The waiting room ────────────────────────────────────────────────────── */

/**
 * Half a sign-in: the password was right, the code has not come back yet.
 *
 * Kept on its own session key, never on auth_user, so every page in the system
 * continues to treat this person as a stranger until the code lands. That is
 * the whole security property, and it is one line: requireLogin() reads
 * auth_user, and nothing here writes it.
 */
function otpPending(string $subjectType, array $payload): void
{
    session_regenerate_id(true);
    $_SESSION['auth_pending'] = [
        'type'    => $subjectType,
        'id'      => (int)($payload['id'] ?? 0),
        'payload' => $payload,
        'since'   => time(),
        'next'    => (string)($payload['_next'] ?? ''),
    ];
}

/** The half-signed-in person, if the wait has not gone stale. */
function otpPendingGet(?string $subjectType = null): ?array
{
    $p = $_SESSION['auth_pending'] ?? null;
    if (!is_array($p) || empty($p['id'])) return null;
    // Fifteen minutes to type a ten-minute code is generous and still bounded;
    // an abandoned half-session should not sit there all day.
    if (time() - (int)($p['since'] ?? 0) > 900) { otpPendingClear(); return null; }
    if ($subjectType !== null && ($p['type'] ?? '') !== $subjectType) return null;
    return $p;
}

function otpPendingClear(): void
{
    unset($_SESSION['auth_pending']);
}
