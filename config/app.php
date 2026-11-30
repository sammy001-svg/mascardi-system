<?php
define('APP_NAME', 'Mascardi Luxury Cars');
define('APP_VERSION', '1.0.0');
// Robust BASE_URL detection
if (!defined('BASE_URL')) {
    $protocol = (isset($_SERVER['HTTPS']) && ($_SERVER['HTTPS'] === 'on' || $_SERVER['HTTPS'] === 1) || isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    
    // Detect script path to handle subdirectory deployments
    $script = $_SERVER['SCRIPT_NAME'] ?? '';
    $dir = str_replace('\\', '/', dirname($script));
    
    // Strip trailing /modules/... or /client/... from the directory
    // This allows BASE_URL to point to the project root even when called from subfolders
    // Any directory that holds pages rather than being the project root must be
    // listed here, or BASE_URL resolves to the subdirectory and every link built
    // from it gains an extra path segment.
    $basePath = preg_replace('/(\/(modules|portal|client|config|includes|assets|showroom|visitorbook|scripts|database))($|\/.*)/', '', $dir);
    $basePath = rtrim($basePath, '/');

    define('BASE_URL', $protocol . '://' . $host . $basePath);
}
define('BASE_PATH', dirname(__DIR__));

// Start session with hardened cookie settings
if (session_status() === PHP_SESSION_NONE) {
    $sessionPath = BASE_PATH . '/sessions';
    if (!is_dir($sessionPath)) {
        @mkdir($sessionPath, 0777, true);
    }
    if (is_writable($sessionPath)) {
        session_save_path($sessionPath);
    }
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => isset($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// ── Remember-me auto-login ───────────────────────────────────
/* While sign-in codes are switched on this is skipped entirely.
 *
 * It has to be. This block turns a cookie into a full session with no password
 * and no code — which is a sign-in, and "every sign-in is verified" cannot
 * survive a door that opens on a cookie alone. There is no sensible way to ask
 * for a code here either: this runs on every request in the system, including
 * every public showroom page, and a page load is not a sign-in attempt.
 *
 * So with codes on, remember-me stops signing anybody in. The rm_user cookie
 * still fills the username in on the form, which is most of what people
 * actually notice about it. The settings page says so in as many words.
 *
 * getSetting() is declared further down this same file; PHP hoists top-level
 * function declarations, so it is callable here.
 */
/* Asked only when there is a cookie to act on. getSetting() loads the whole
   settings table on its first call, and a visitor reading the showroom should
   not pay for that to answer a question about a cookie they do not have. */
$__otpGuardsLogin = false;
if (!empty($_COOKIE['rm_tok']) && function_exists('getDB')) {
    try {
        $__otpGuardsLogin = getSetting('otp_enabled', '0') === '1'
                         && getSetting('otp_for_staff', '1') === '1';
    } catch (\Throwable $__e) { $__otpGuardsLogin = false; }
}

if (!$__otpGuardsLogin && !isset($_SESSION['auth_user']) && !empty($_COOKIE['rm_tok']) && function_exists('getDB')) {
    try {
        $db   = getDB();
        $hash = hash('sha256', $_COOKIE['rm_tok']);
        $stmt = $db->prepare("
            SELECT rt.id AS token_id, rt.created_at AS token_created, u.*
            FROM remember_tokens rt
            JOIN users u ON u.id = rt.user_id
            WHERE rt.token_hash = ? AND rt.expires_at > NOW() AND u.status = 'active'
            LIMIT 1
        ");
        $stmt->execute([$hash]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            // Rotate the token only once a week — NOT on every request. Rotating
            // every time creates a race: the browser fires several requests in
            // parallel on startup (restored tabs, service worker, manifest), the
            // first one invalidates the token, and the others then treat the
            // still-in-flight cookie as stale and wipe remember-me entirely.
            $tokenAge = time() - (strtotime($row['token_created'] ?? '') ?: time());
            if ($tokenAge > 7 * 86400) {
                $newToken = bin2hex(random_bytes(32));
                $newHash  = hash('sha256', $newToken);
                // Grace period instead of instant delete: parallel requests still
                // carrying the old cookie keep working for a couple of minutes.
                $db->prepare("UPDATE remember_tokens SET expires_at = DATE_ADD(NOW(), INTERVAL 2 MINUTE) WHERE id = ?")
                   ->execute([$row['token_id']]);
                $db->prepare("INSERT INTO remember_tokens (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 10 YEAR))")
                   ->execute([$row['id'], $newHash]);
                setcookie('rm_tok', $newToken, [
                    'expires'  => time() + 10 * 365 * 86400,
                    'path'     => '/',
                    'httponly' => true,
                    'samesite' => 'Lax',
                    'secure'   => isset($_SERVER['HTTPS']),
                ]);
            }
            session_regenerate_id(true);
            $_SESSION['auth_user'] = [
                'id'          => (int)$row['id'],
                'name'        => $row['name'],
                'username'    => $row['username'],
                'role'        => $row['role'],
                'linked_id'   => $row['linked_id'],
                'linked_type' => $row['linked_type'],
                'location_id' => $row['location_id'] ?? null,
            ];
            $_SESSION['last_activity']    = time();
            $_SESSION['sess_regenerated'] = time();
            $db->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([$row['id']]);
        } else {
            // Token expired or invalid — clear the stale cookie
            setcookie('rm_tok', '', time() - 3600, '/', '', isset($_SERVER['HTTPS']), true);
        }
        unset($db, $stmt, $row, $hash, $newToken, $newHash);
    } catch (Exception $e) {
        // Silently fail — user signs in manually
    }
}

// ── Session timeout (30 min inactivity) ─────────────────────
if (isset($_SESSION['auth_user'])) {
    $timeout = 1800;

    // The reception kiosk is a shared, unattended screen that has to be ready
    // whenever somebody walks in. Thirty quiet minutes is normal there, and being
    // logged out means either turning visitors away or keeping the password
    // written down beside the screen — so it gets a working day instead.
    //
    // Safe to lengthen for this role specifically because the account is confined
    // to the visitors book (see _confineVisitorBook) and can reach nothing else,
    // and because the kiosk page clears any half-typed personal details on its own
    // after VISITOR_KIOSK_IDLE. It still expires overnight rather than never.
    if (($_SESSION['auth_user']['role'] ?? '') === 'visitor_book') {
        $timeout = 14 * 3600;
    }
    if (isset($_SESSION['last_activity']) && (time() - $_SESSION['last_activity']) > $timeout) {
        session_unset();
        session_destroy();
        session_start();
        setcookie(session_name(), '', time() - 3600, '/');
        header('Location: ' . (defined('BASE_URL') ? BASE_URL : '') . '/login.php?timeout=1');
        exit;
    }
    $_SESSION['last_activity'] = time();

    // Regenerate session ID every 15 minutes to prevent fixation
    if (!isset($_SESSION['sess_regenerated'])) {
        $_SESSION['sess_regenerated'] = time();
    } elseif ((time() - $_SESSION['sess_regenerated']) > 900) {
        session_regenerate_id(true);
        $_SESSION['sess_regenerated'] = time();
    }
}

// ── CSRF token ───────────────────────────────────────────────
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

// ── Global error & exception handling ───────────────────────────────────────
if (!defined('APP_DEBUG')) define('APP_DEBUG', false);

// The company's contact details, pushed to `settings` once per version bump.
// See companyContact() below for why they are applied rather than defaulted.
// 3: the WhatsApp override is cleared as well. Version 2 set company_phone
// and has already run on the live site, so a new number is needed for this
// to fire at all.
if (!defined('COMPANY_CONTACT_VERSION')) define('COMPANY_CONTACT_VERSION', '3');
if (!defined('COMPANY_CONTACT_PHONE'))   define('COMPANY_CONTACT_PHONE', '+254 717 277777');
if (!defined('COMPANY_CONTACT_EMAIL'))   define('COMPANY_CONTACT_EMAIL', 'sales@mascardi.co');

set_error_handler(function(int $errno, string $errstr, string $errfile, int $errline): bool {
    if (!(error_reporting() & $errno)) return false;
    $msg = "PHP Error [{$errno}]: {$errstr} in {$errfile}:{$errline}";
    error_log($msg);
    if (defined('APP_DEBUG') && APP_DEBUG) {
        echo '<pre style="background:#fee;padding:10px;border:1px solid #f00;font-size:12px">' . htmlspecialchars($msg) . '</pre>';
    }
    return true;
});

set_exception_handler(function(Throwable $e): void {
    $msg = get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine();
    error_log($msg);
    // Discard any partial HTML buffered by header.php's ob_start() so the error
    // page renders cleanly instead of being appended after a broken page layout.
    while (ob_get_level() > 0) { ob_end_clean(); }
    if (headers_sent()) { echo '<p style="color:red">An error occurred.</p>'; return; }
    http_response_code(500);
    if (defined('APP_DEBUG') && APP_DEBUG) {
        echo '<pre style="background:#fee;padding:20px;border:1px solid #f00;font-size:12px">';
        echo htmlspecialchars($msg . "\n\nStack Trace:\n" . $e->getTraceAsString());
        echo '</pre>';
    } else {
        include dirname(__DIR__) . '/includes/error500.php';
    }
    exit;
});

// Flash message helpers
function setFlash(string $type, string $message): void {
    $_SESSION['flash'] = ['type' => $type, 'message' => $message];
}

function getFlash(): ?array {
    if (isset($_SESSION['flash'])) {
        $flash = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $flash;
    }
    return null;
}

// Get app setting from DB
function getSetting(string $key, string $default = ''): string {
    static $settings = null;
    if ($settings === null) {
        try {
            $db = getDB();
            $rows = $db->query("SELECT setting_key, setting_value FROM settings")->fetchAll();
            $settings = array_column($rows, 'setting_value', 'setting_key');
        } catch (Exception $e) {
            $settings = [];
        }
    }
    return $settings[$key] ?? $default;
}

/**
 * The eleven characters that identify a film on YouTube, out of whatever was
 * pasted in.
 *
 * Somebody setting the homepage film will copy what is in the address bar, and
 * that comes in half a dozen shapes -- the watch page, a share link, a Shorts
 * link, an embed, with a playlist or a timestamp hanging off the end. All of
 * them carry the same id, and only the id is wanted: it is the embed address
 * that gets built, not the link that was copied.
 *
 * Returns '' for anything that is not a YouTube address, which is the signal
 * to fall back rather than to put a broken frame on the front page.
 */
function youtubeId(?string $value): string
{
    $value = trim((string)$value);
    if ($value === '') {
        return '';
    }
    // Already just the id.
    if (preg_match('~^[A-Za-z0-9_-]{11}$~', $value)) {
        return $value;
    }
    foreach ([
        '~[?&]v=([A-Za-z0-9_-]{11})~',        // watch?v=ID
        '~youtu\.be/([A-Za-z0-9_-]{11})~',    // youtu.be/ID
        '~/embed/([A-Za-z0-9_-]{11})~',       // /embed/ID
        '~/shorts/([A-Za-z0-9_-]{11})~',      // /shorts/ID
        '~/live/([A-Za-z0-9_-]{11})~',        // /live/ID
    ] as $pattern) {
        if (preg_match($pattern, $value, $m)) {
            return $m[1];
        }
    }
    return '';
}

/**
 * Resolve the uploaded company logo to a usable URL + filesystem path.
 *
 * The logo always lives at /assets/images/<file>. Historically the setting
 * value was stored as the full path ('/assets/images/company_logo.png'), but
 * the many templates across the system build '/assets/images/' . value and so
 * expect a bare filename ('company_logo.png'). To make every template render
 * correctly, this normalizes to a bare filename and self-heals a legacy value
 * once (a single UPDATE on the first page load after deploy).
 *
 * Returns ['url' => cache-busted URL or '', 'file' => abs path or '', 'exists' => bool].
 */
function companyLogo(): array {
    $raw = trim(getSetting('company_logo', ''));
    if ($raw === '') return ['url' => '', 'file' => '', 'exists' => false];

    $base = basename(str_replace('\\', '/', $raw));   // -> company_logo.png
    if ($base !== $raw) {
        // Legacy full-path value: rewrite it to the bare filename so the
        // templates that don't use this helper also start working.
        try {
            getDB()->prepare("UPDATE settings SET setting_value=? WHERE setting_key='company_logo'")
                   ->execute([$base]);
        } catch (\Throwable $_) {}
    }

    $rel    = '/assets/images/' . $base;
    $file   = BASE_PATH . $rel;
    $exists = is_file($file);
    return [
        'url'    => $exists ? BASE_URL . $rel . '?v=' . @filemtime($file) : '',
        'file'   => $file,
        'exists' => $exists,
    ];
}

/**
 * The company's own phone number and e-mail address.
 *
 * These live in `settings`, so changing them in the repository changes nothing
 * on a site where a value has already been saved -- and every install has one,
 * because opening the Settings page seeds the keys. The pair below is therefore
 * applied once, on the first page load after deploy, in the same self-healing
 * way companyLogo() rewrites a legacy path.
 *
 * Once is the whole point. The marker means an administrator who later edits
 * these in Settings is never overwritten by a deploy; bump the version only to
 * push a new pair deliberately.
 *
 * The healing load must not read through getSetting()'s cache, which was filled
 * before the UPDATE ran, so the new values are returned directly.
 */
function companyContact(): array {
    $phone = trim(getSetting('company_phone', ''));
    $email = trim(getSetting('company_email', ''));

    if (getSetting('company_contact_version', '') !== COMPANY_CONTACT_VERSION) {
        $phone = COMPANY_CONTACT_PHONE;
        $email = COMPANY_CONTACT_EMAIL;
        try {
            $put = getDB()->prepare(
                "INSERT INTO settings (setting_key, setting_value) VALUES (?,?)
                 ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)"
            );
            $put->execute(['company_phone', $phone]);
            $put->execute(['company_email', $email]);
            /* The public pages read whatsapp_number first and fall back to
               company_phone, so a number left here is a second company phone
               nobody remembers setting -- and it was one the office had stopped
               using.

               Deleted, not blanked. getSetting() hands back whatever is stored
               and only uses its default when the key is absent, so an empty row
               yields an empty string: $whatsappPhone would be '', the button is
               wrapped in if ($whatsappPhone), and WHATSAPP US would vanish from
               every page on the site. Removing the row is what makes the
               fallback to company_phone actually happen.

               If the yard does get a WhatsApp line of its own, putting it back
               in Settings is all that is needed: this runs once. */
            try {
                getDB()->prepare("DELETE FROM settings WHERE setting_key = 'whatsapp_number'")
                       ->execute();
            } catch (\Throwable $_) {}
            $put->execute(['company_contact_version', COMPANY_CONTACT_VERSION]);
        } catch (\Throwable $_) {}
    }

    return ['phone' => $phone, 'email' => $email];
}
