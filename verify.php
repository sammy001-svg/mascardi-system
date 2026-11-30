<?php
/**
 * The second half of signing in, for staff.
 *
 * The password was accepted on /login.php and nothing was granted: the account
 * is sitting in $_SESSION['auth_pending'], which no other page in the system
 * reads. requireLogin() reads auth_user, and the only line in the codebase
 * that writes auth_user from a pending one is below, after the code comes
 * back. That is the whole security property, and it is deliberately one place.
 */
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/otp.php';

// Already through the door.
if (!empty($_SESSION['auth_user'])) {
    header('Location: ' . BASE_URL . '/index.php');
    exit;
}

$pending = otpPendingGet('user');
if (!$pending) {
    // Nothing waiting, or the wait went stale. Back to the start rather than a
    // form that cannot do anything.
    header('Location: ' . BASE_URL . '/login.php?expired=1');
    exit;
}

$db      = getDB();
$user    = $pending['payload'];
$error   = '';
$note    = '';
$issued  = $_SESSION['auth_pending']['issued'] ?? null;

/** Puts the waiting account into the session properly and sends them on. */
function otpAdmit(PDO $db, array $pending): void
{
    $user = $pending['payload'];
    session_regenerate_id(true);
    $_SESSION['auth_user'] = [
        'id'          => (int)$user['id'],
        'name'        => $user['name']        ?? '',
        'username'    => $user['username']    ?? '',
        'role'        => $user['role']        ?? '',
        'linked_id'   => $user['linked_id']   ?? null,
        'linked_type' => $user['linked_type'] ?? null,
        'location_id' => $user['location_id'] ?? null,
    ];
    $_SESSION['last_activity']    = time();
    $_SESSION['sess_regenerated'] = time();
    otpPendingClear();

    try { $db->prepare("UPDATE users SET last_login = NOW() WHERE id = ?")->execute([(int)$user['id']]); }
    catch (\Throwable $_) {}

    // The remember-me cookie is only written now, so a browser can never be
    // trusted on the strength of a password alone.
    if (!empty($user['_remember']) && function_exists('_issueRememberToken')) {
        _issueRememberToken($db, (int)$user['id'], (string)($user['username'] ?? ''));
    }

    if (($user['role'] ?? '') === 'visitor_book') {
        header('Location: ' . BASE_URL . '/visitorbook/index.php');
        exit;
    }
    $next = (string)($pending['next'] ?? '');
    header('Location: ' . ($next !== '' && str_starts_with($next, '/') ? $next : BASE_URL . '/index.php'));
    exit;
}

/* ── Send the first code on arrival ──────────────────────────────────────── */
if ($issued === null && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $r = otpIssue($db, 'user', (int)$user['id'], (string)($user['name'] ?? ''),
                  ['email' => $user['email'] ?? '', 'phone' => $user['phone'] ?? '']);
    $_SESSION['auth_pending']['issued'] = $r;
    $issued = $r;
}

/* ── Actions ─────────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $do = (string)($_POST['do'] ?? 'check');

    if ($do === 'resend') {
        $wait = otpResendWait($db, 'user', (int)$user['id']);
        if ($wait > 0) {
            $error = 'A code has just gone out. Give it ' . $wait . ' more second'
                   . ($wait === 1 ? '' : 's') . ' before asking for another.';
        } else {
            $r = otpIssue($db, 'user', (int)$user['id'], (string)($user['name'] ?? ''),
                          ['email' => $user['email'] ?? '', 'phone' => $user['phone'] ?? '']);
            $_SESSION['auth_pending']['issued'] = $r;
            $issued = $r;
            $note   = $r['sent'] ? 'A new code is on its way.' : '';
            $error  = $r['sent'] ? '' : ($r['error'] ?: 'The code could not be sent just now.');
        }
    } elseif ($do === 'cancel') {
        otpPendingClear();
        header('Location: ' . BASE_URL . '/login.php');
        exit;
    } else {
        $r = otpCheck($db, 'user', (int)$user['id'], (string)($_POST['code'] ?? ''));
        if ($r['ok']) {
            otpAdmit($db, $pending);
        }
        $error = $r['error'];
    }
}

$dests      = $issued['destinations'] ?? [];
$bootstrap  = !empty($issued['bootstrap']);
$sentOk     = !empty($issued['sent']);
$company    = getSetting('company_name', 'Mascardi');
$waitLeft   = otpResendWait($db, 'user', (int)$user['id']);
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Sign-in code · <?= e($company) ?></title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root { --ink:#0f172a; --line:#1e293b; --accent:#2563eb; }
* { box-sizing: border-box; }
body {
    margin: 0; min-height: 100vh; font-family: 'Inter', system-ui, sans-serif;
    background: radial-gradient(1200px 600px at 50% -10%, #16233c 0%, #0b1120 55%, #070b14 100%);
    color: #e2e8f0; display: flex; align-items: center; justify-content: center; padding: 24px 16px;
}
.vf { width: 100%; max-width: 440px; }
.vf-card {
    background: rgba(17,25,40,.86); border: 1px solid rgba(148,163,184,.16);
    border-radius: 16px; padding: 34px 30px; backdrop-filter: blur(14px);
    box-shadow: 0 30px 70px rgba(0,0,0,.55);
}
.vf-ico {
    width: 54px; height: 54px; border-radius: 14px; display: flex; align-items: center;
    justify-content: center; margin: 0 auto 18px; font-size: 21px; color: #fff;
    background: linear-gradient(135deg, #2563eb, #1d4ed8);
    box-shadow: 0 10px 26px rgba(37,99,235,.38);
}
h1 { font-size: 21px; font-weight: 700; text-align: center; margin: 0 0 6px; letter-spacing: -.01em; }
.vf-sub { text-align: center; color: #94a3b8; font-size: 13.5px; line-height: 1.6; margin: 0 0 24px; }
.vf-dest { color: #e2e8f0; font-weight: 600; }

.vf-code {
    width: 100%; text-align: center; font-size: 30px; font-weight: 700; letter-spacing: 14px;
    padding: 16px 12px 16px 26px; border-radius: 12px; font-family: 'Inter', monospace;
    background: rgba(2,6,23,.65); border: 1px solid rgba(148,163,184,.22); color: #fff;
    transition: border-color .18s, box-shadow .18s;
}
.vf-code:focus { outline: none; border-color: var(--accent); box-shadow: 0 0 0 4px rgba(37,99,235,.18); }
.vf-code::placeholder { color: #334155; letter-spacing: 14px; }

.vf-btn {
    width: 100%; margin-top: 16px; padding: 13px; border: none; border-radius: 12px;
    background: linear-gradient(135deg, #2563eb, #1d4ed8); color: #fff; font-weight: 600;
    font-size: 14.5px; cursor: pointer; font-family: inherit;
    transition: transform .15s, box-shadow .15s;
}
.vf-btn:hover { transform: translateY(-1px); box-shadow: 0 12px 26px rgba(37,99,235,.34); }
.vf-btn:disabled { opacity: .55; cursor: not-allowed; transform: none; box-shadow: none; }

.vf-row { display: flex; justify-content: space-between; align-items: center; margin-top: 18px; gap: 12px; }
.vf-link {
    background: none; border: none; color: #94a3b8; font-size: 13px; cursor: pointer;
    padding: 0; font-family: inherit; text-decoration: none;
}
.vf-link:hover:not(:disabled) { color: #e2e8f0; text-decoration: underline; }
.vf-link:disabled { opacity: .45; cursor: not-allowed; }

.vf-alert { border-radius: 10px; padding: 11px 14px; font-size: 13px; margin-bottom: 18px; line-height: 1.55; }
.vf-bad  { background: rgba(220,38,38,.12);  border: 1px solid rgba(248,113,113,.32); color: #fca5a5; }
.vf-good { background: rgba(22,163,74,.12);  border: 1px solid rgba(74,222,128,.3);  color: #86efac; }
.vf-warn { background: rgba(217,119,6,.12);  border: 1px solid rgba(251,191,36,.3);  color: #fcd34d; }

.vf-foot { text-align: center; margin-top: 22px; color: #475569; font-size: 12px; }
@media (max-width: 420px) {
    .vf-card { padding: 26px 20px; }
    .vf-code { font-size: 25px; letter-spacing: 10px; padding-left: 22px; }
}
</style>
</head>
<body>
<div class="vf">
    <div class="vf-card">
        <div class="vf-ico"><i class="fa fa-shield-halved"></i></div>
        <h1>Check it is you</h1>

        <?php if ($dests && $sentOk): ?>
        <p class="vf-sub">
            A <?= OTP_LENGTH ?>-digit code has gone to
            <?php /* Printed one at a time so each keeps its own styling. */ ?>
            <?php foreach ($dests as $i => $d): ?><span class="vf-dest"><?= e($d) ?></span><?= $i < count($dests) - 2 ? ', ' : ($i === count($dests) - 2 ? ' and ' : '') ?><?php endforeach; ?>.
            It is good for <?= OTP_TTL_MINUTES ?> minutes.
        </p>
        <?php elseif ($dests): ?>
        <p class="vf-sub">
            The code was meant for
            <?php foreach ($dests as $i => $d): ?><span class="vf-dest"><?= e($d) ?></span><?= $i < count($dests) - 2 ? ', ' : ($i === count($dests) - 2 ? ' and ' : '') ?><?php endforeach; ?>.
        </p>
        <?php else: ?>
        <p class="vf-sub">Enter the code for <strong><?= e((string)($user['username'] ?? '')) ?></strong>.</p>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="vf-alert vf-bad"><i class="fa fa-circle-exclamation me-1"></i><?= e($error) ?></div>
        <?php elseif ($note): ?>
            <div class="vf-alert vf-good"><i class="fa fa-circle-check me-1"></i><?= e($note) ?></div>
        <?php endif; ?>

        <?php if (!$sentOk && $bootstrap): ?>
            <div class="vf-alert vf-warn">
                <i class="fa fa-key me-1"></i>
                No code could be sent — nothing is set up to deliver one yet. Use the setup code
                to get in, then add an email address or phone number under
                <strong>Settings → Sign-in Codes</strong>.
            </div>
        <?php elseif (!$sentOk && !$dests): ?>
            <div class="vf-alert vf-warn">
                <i class="fa fa-triangle-exclamation me-1"></i>
                There is no way to send you a code. Ask an administrator to put an email address
                or phone number on your account.
            </div>
        <?php elseif (!$sentOk): ?>
            <div class="vf-alert vf-warn">
                <i class="fa fa-triangle-exclamation me-1"></i>
                The code could not be sent just now. Try asking for another, or call the office.
            </div>
        <?php endif; ?>

        <form method="POST" autocomplete="off" id="vfForm">
            <?= csrfField() ?>
            <input type="hidden" name="do" value="check">
            <input type="text" name="code" class="vf-code" id="vfCode"
                   inputmode="numeric" pattern="[0-9]*" autocomplete="one-time-code"
                   maxlength="<?= OTP_LENGTH ?>" placeholder="<?= str_repeat('·', OTP_LENGTH) ?>"
                   aria-label="Sign-in code" autofocus required>
            <button class="vf-btn" type="submit" id="vfGo">
                <i class="fa fa-arrow-right-to-bracket me-1"></i>Sign in
            </button>
        </form>

        <div class="vf-row">
            <form method="POST" class="m-0">
                <?= csrfField() ?>
                <input type="hidden" name="do" value="resend">
                <button class="vf-link" type="submit" id="vfResend"
                        <?= $waitLeft > 0 ? 'disabled data-wait="' . (int)$waitLeft . '"' : '' ?>>
                    <i class="fa fa-rotate-right me-1"></i><span id="vfResendTxt">Send another code</span>
                </button>
            </form>
            <form method="POST" class="m-0">
                <?= csrfField() ?>
                <input type="hidden" name="do" value="cancel">
                <button class="vf-link" type="submit"><i class="fa fa-xmark me-1"></i>Not you? Start again</button>
            </form>
        </div>
    </div>
    <div class="vf-foot">Signing in as <?= e((string)($user['username'] ?? '')) ?> · <?= e($company) ?></div>
</div>

<script>
(function () {
    var box = document.getElementById('vfCode');
    var go  = document.getElementById('vfGo');

    /* Digits only, and submit itself once the last one lands: on a phone the
       code arrives, is tapped in, and the keyboard is still covering the
       button. */
    box.addEventListener('input', function () {
        var was = box.value;
        box.value = was.replace(/\D/g, '').slice(0, <?= OTP_LENGTH ?>);
        if (box.value.length === <?= OTP_LENGTH ?>) {
            go.disabled = true;
            go.innerHTML = '<i class="fa fa-circle-notch fa-spin me-1"></i>Checking…';
            document.getElementById('vfForm').submit();
        }
    });

    /* A pasted code arrives all at once; the input event above covers it. */
    box.addEventListener('paste', function () { setTimeout(function () {
        box.dispatchEvent(new Event('input'));
    }, 0); });

    /* The resend button counts itself back in, rather than looking broken. */
    var rs = document.getElementById('vfResend');
    var txt = document.getElementById('vfResendTxt');
    var left = rs && parseInt(rs.getAttribute('data-wait') || '0', 10);
    if (rs && left > 0) {
        var tick = setInterval(function () {
            left -= 1;
            if (left <= 0) {
                clearInterval(tick);
                rs.disabled = false;
                txt.textContent = 'Send another code';
            } else {
                txt.textContent = 'Send another code in ' + left + 's';
            }
        }, 1000);
    }
}());
</script>
</body>
</html>
