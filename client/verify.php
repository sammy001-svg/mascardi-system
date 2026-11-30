<?php
/**
 * The second half of signing in, for customers.
 *
 * The same gate as the staff door, wearing the client portal's clothes. The
 * logic lives in includes/otp.php and is shared; what differs is that a
 * customer is in $_SESSION['_client'], never auth_user, so the promotion at
 * the end goes through clientPortalSignIn() rather than building the array by
 * hand.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/client_auth.php';
require_once __DIR__ . '/../includes/otp.php';

if (!empty($_SESSION['_client'])) {
    header('Location: ' . BASE_URL . '/client/index.php');
    exit;
}

$pending = otpPendingGet('client');
if (!$pending) {
    header('Location: ' . BASE_URL . '/client/login.php?expired=1');
    exit;
}

$db     = getDB();
$client = $pending['payload'];
$error  = '';
$note   = '';
$issued = $_SESSION['auth_pending']['issued'] ?? null;

if ($issued === null && $_SERVER['REQUEST_METHOD'] === 'GET') {
    $r = otpIssue($db, 'client', (int)$client['id'], (string)($client['name'] ?? ''),
                  ['email' => $client['email'] ?? '', 'phone' => $client['phone'] ?? '']);
    $_SESSION['auth_pending']['issued'] = $r;
    $issued = $r;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $do = (string)($_POST['do'] ?? 'check');

    if ($do === 'resend') {
        $wait = otpResendWait($db, 'client', (int)$client['id']);
        if ($wait > 0) {
            $error = 'A code has just gone out. Give it ' . $wait . ' more second'
                   . ($wait === 1 ? '' : 's') . ' before asking for another.';
        } else {
            $r = otpIssue($db, 'client', (int)$client['id'], (string)($client['name'] ?? ''),
                          ['email' => $client['email'] ?? '', 'phone' => $client['phone'] ?? '']);
            $_SESSION['auth_pending']['issued'] = $r;
            $issued = $r;
            $note   = $r['sent'] ? 'A new code is on its way.' : '';
            $error  = $r['sent'] ? '' : ($r['error'] ?: 'The code could not be sent just now.');
        }
    } elseif ($do === 'cancel') {
        otpPendingClear();
        header('Location: ' . BASE_URL . '/client/login.php');
        exit;
    } else {
        $r = otpCheck($db, 'client', (int)$client['id'], (string)($_POST['code'] ?? ''));
        if ($r['ok']) {
            otpPendingClear();
            clientPortalSignIn($client);
            try { $db->prepare("UPDATE clients SET portal_last_login = NOW() WHERE id = ?")
                     ->execute([(int)$client['id']]); } catch (\Throwable $_) {}
            header('Location: ' . BASE_URL . '/client/index.php');
            exit;
        }
        $error = $r['error'];
    }
}

$dests   = $issued['destinations'] ?? [];
$sentOk  = !empty($issued['sent']);
$company = getSetting('company_name', 'Mascardi');
$waitLeft = otpResendWait($db, 'client', (int)$client['id']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Your access code · <?= e($company) ?></title>
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
:root { --neon:#ff2a1f; --brand:#7A0502; }
* { box-sizing: border-box; }
body {
    margin: 0; min-height: 100vh; font-family: 'Inter', system-ui, sans-serif;
    background: radial-gradient(900px 520px at 50% -8%, #1b0504 0%, #0d0202 55%, #070101 100%);
    color: #f1e9e8; display: flex; align-items: center; justify-content: center; padding: 24px 16px;
}
.cv { width: 100%; max-width: 430px; }
.cv-card {
    background: rgba(18,6,6,.84); border: 1px solid rgba(255,42,31,.18);
    border-radius: 18px; padding: 36px 30px; backdrop-filter: blur(14px);
    box-shadow: 0 30px 70px rgba(0,0,0,.6), 0 0 48px rgba(255,42,31,.07);
}
.cv-ico {
    width: 54px; height: 54px; border-radius: 15px; display: flex; align-items: center;
    justify-content: center; margin: 0 auto 18px; font-size: 21px; color: #fff;
    background: linear-gradient(135deg, var(--neon), var(--brand));
    box-shadow: 0 10px 28px rgba(255,42,31,.32);
}
h1 { font-size: 21px; font-weight: 700; text-align: center; margin: 0 0 6px; }
.cv-sub { text-align: center; color: #b9a4a2; font-size: 13.5px; line-height: 1.6; margin: 0 0 24px; }
.cv-dest { color: #fff; font-weight: 600; }
.cv-code {
    width: 100%; text-align: center; font-size: 30px; font-weight: 700; letter-spacing: 14px;
    padding: 16px 12px 16px 26px; border-radius: 12px;
    background: rgba(0,0,0,.5); border: 1px solid rgba(255,255,255,.14); color: #fff;
    font-family: 'Inter', monospace; transition: border-color .18s, box-shadow .18s;
}
.cv-code:focus { outline: none; border-color: var(--neon); box-shadow: 0 0 0 4px rgba(255,42,31,.16); }
.cv-code::placeholder { color: #3a2020; letter-spacing: 14px; }
.cv-btn {
    width: 100%; margin-top: 16px; padding: 13px; border: none; border-radius: 12px;
    background: linear-gradient(135deg, var(--neon), var(--brand)); color: #fff;
    font-weight: 600; font-size: 14.5px; cursor: pointer; font-family: inherit;
    transition: transform .15s, box-shadow .15s;
}
.cv-btn:hover { transform: translateY(-1px); box-shadow: 0 12px 28px rgba(255,42,31,.3); }
.cv-btn:disabled { opacity: .55; cursor: not-allowed; transform: none; box-shadow: none; }
.cv-row { display: flex; justify-content: space-between; align-items: center; margin-top: 18px; gap: 12px; }
.cv-link {
    background: none; border: none; color: #a1908e; font-size: 13px; cursor: pointer;
    padding: 0; font-family: inherit;
}
.cv-link:hover:not(:disabled) { color: #fff; text-decoration: underline; }
.cv-link:disabled { opacity: .45; cursor: not-allowed; }
.cv-alert { border-radius: 10px; padding: 11px 14px; font-size: 13px; margin-bottom: 18px; line-height: 1.55; }
.cv-bad  { background: rgba(220,38,38,.14); border: 1px solid rgba(248,113,113,.3); color: #fca5a5; }
.cv-good { background: rgba(22,163,74,.12); border: 1px solid rgba(74,222,128,.28); color: #86efac; }
.cv-warn { background: rgba(217,119,6,.14); border: 1px solid rgba(251,191,36,.28); color: #fcd34d; }
.cv-foot { text-align: center; margin-top: 22px; color: #5c4b4a; font-size: 12px; }
@media (max-width: 420px) {
    .cv-card { padding: 28px 20px; }
    .cv-code { font-size: 25px; letter-spacing: 10px; padding-left: 22px; }
}
</style>
</head>
<body>
<div class="cv">
    <div class="cv-card">
        <div class="cv-ico"><i class="fa fa-shield-halved"></i></div>
        <h1>Check it is you</h1>

        <?php if ($dests && $sentOk): ?>
        <p class="cv-sub">
            A <?= OTP_LENGTH ?>-digit code has gone to
            <?php foreach ($dests as $i => $d): ?><span class="cv-dest"><?= e($d) ?></span><?= $i < count($dests) - 2 ? ', ' : ($i === count($dests) - 2 ? ' and ' : '') ?><?php endforeach; ?>.
            It is good for <?= OTP_TTL_MINUTES ?> minutes.
        </p>
        <?php elseif ($dests): ?>
        <p class="cv-sub">
            The code was meant for
            <?php foreach ($dests as $i => $d): ?><span class="cv-dest"><?= e($d) ?></span><?= $i < count($dests) - 2 ? ', ' : ($i === count($dests) - 2 ? ' and ' : '') ?><?php endforeach; ?>.
        </p>
        <?php else: ?>
        <p class="cv-sub">Enter the code we sent you.</p>
        <?php endif; ?>

        <?php if ($error): ?>
            <div class="cv-alert cv-bad"><i class="fa fa-circle-exclamation me-1"></i><?= e($error) ?></div>
        <?php elseif ($note): ?>
            <div class="cv-alert cv-good"><i class="fa fa-circle-check me-1"></i><?= e($note) ?></div>
        <?php endif; ?>

        <?php if (!$sentOk): ?>
            <div class="cv-alert cv-warn">
                <i class="fa fa-triangle-exclamation me-1"></i>
                We could not send your code just now. Try again in a moment, or call us and we
                will let you in by hand.
            </div>
        <?php endif; ?>

        <form method="POST" autocomplete="off" id="cvForm">
            <?= csrfField() ?>
            <input type="hidden" name="do" value="check">
            <input type="text" name="code" class="cv-code" id="cvCode"
                   inputmode="numeric" pattern="[0-9]*" autocomplete="one-time-code"
                   maxlength="<?= OTP_LENGTH ?>" placeholder="<?= str_repeat('·', OTP_LENGTH) ?>"
                   aria-label="Access code" autofocus required>
            <button class="cv-btn" type="submit" id="cvGo">
                <i class="fa fa-arrow-right-to-bracket me-1"></i>Enter the portal
            </button>
        </form>

        <div class="cv-row">
            <form method="POST" style="margin:0">
                <?= csrfField() ?>
                <input type="hidden" name="do" value="resend">
                <button class="cv-link" type="submit" id="cvResend"
                        <?= $waitLeft > 0 ? 'disabled data-wait="' . (int)$waitLeft . '"' : '' ?>>
                    <i class="fa fa-rotate-right me-1"></i><span id="cvResendTxt">Send another code</span>
                </button>
            </form>
            <form method="POST" style="margin:0">
                <?= csrfField() ?>
                <input type="hidden" name="do" value="cancel">
                <button class="cv-link" type="submit"><i class="fa fa-xmark me-1"></i>Start again</button>
            </form>
        </div>
    </div>
    <div class="cv-foot"><?= e($company) ?> · Client Portal</div>
</div>

<script>
(function () {
    var box = document.getElementById('cvCode');
    var go  = document.getElementById('cvGo');
    box.addEventListener('input', function () {
        box.value = box.value.replace(/\D/g, '').slice(0, <?= OTP_LENGTH ?>);
        if (box.value.length === <?= OTP_LENGTH ?>) {
            go.disabled = true;
            go.innerHTML = '<i class="fa fa-circle-notch fa-spin me-1"></i>Checking…';
            document.getElementById('cvForm').submit();
        }
    });
    box.addEventListener('paste', function () {
        setTimeout(function () { box.dispatchEvent(new Event('input')); }, 0);
    });
    var rs = document.getElementById('cvResend');
    var txt = document.getElementById('cvResendTxt');
    var left = rs && parseInt(rs.getAttribute('data-wait') || '0', 10);
    if (rs && left > 0) {
        var tick = setInterval(function () {
            left -= 1;
            if (left <= 0) { clearInterval(tick); rs.disabled = false; txt.textContent = 'Send another code'; }
            else { txt.textContent = 'Send another code in ' + left + 's'; }
        }, 1000);
    }
}());
</script>
</body>
</html>
