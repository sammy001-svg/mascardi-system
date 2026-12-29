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
<html lang="en" data-theme="dark">
<head>
<?php /* The client portal's look: dark unless the customer picked light. */ ?>
<script>
(function () {
    try { if (localStorage.getItem('mascardiClientTheme') === 'light') document.documentElement.setAttribute('data-theme', 'light'); } catch (e) {}
}());
</script>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Your access code · <?= e($company) ?></title>
<link href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css" rel="stylesheet">
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&display=swap" rel="stylesheet">
<style>
/* The client portal's colours: the house blue to sky, on navy (or light). */
:root {
    --grad: linear-gradient(135deg, #1d4ed8 0%, #2563eb 48%, #0ea5e9 100%);
    --bg: #f3f6fb; --card: #ffffff; --line: #e5eaf3; --field: #f8fafc;
    --ink: #0f172a; --ink-2: #475569; --ink-3: #94a3b8;
}
html[data-theme="dark"] {
    --bg: #0a1020; --card: #111a2e; --line: #1e2a44; --field: #0d1527;
    --ink: #e6edf7; --ink-2: #9fb0c8; --ink-3: #66789a;
    color-scheme: dark;
}
* { box-sizing: border-box; }
body {
    margin: 0; min-height: 100vh; font-family: 'Inter', system-ui, sans-serif; color: var(--ink);
    background:
        radial-gradient(900px 520px at 50% -8%, rgba(37, 99, 235, .22) 0%, transparent 60%),
        radial-gradient(700px 400px at 100% 110%, rgba(14, 165, 233, .12), transparent 60%),
        var(--bg);
    display: flex; align-items: center; justify-content: center; padding: 24px 16px;
}
.cv { width: 100%; max-width: 430px; }
.cv-card {
    position: relative; background: var(--card); border: 1px solid var(--line);
    border-radius: 22px; padding: 36px 30px;
    box-shadow: 0 30px 70px -30px rgba(15, 23, 42, .35);
}
html[data-theme="dark"] .cv-card { box-shadow: 0 30px 70px -30px rgba(0, 0, 0, .75); }
.cv-card::before { content: ''; position: absolute; left: 26px; right: 26px; top: -1px; height: 3px; border-radius: 0 0 3px 3px; background: var(--grad); }
.cv-ico {
    width: 54px; height: 54px; border-radius: 15px; display: flex; align-items: center;
    justify-content: center; margin: 0 auto 18px; font-size: 21px; color: #fff;
    background: var(--grad); box-shadow: 0 10px 28px rgba(37, 99, 235, .4);
}
h1 { font-size: 21px; font-weight: 800; text-align: center; margin: 0 0 6px; }
.cv-sub { text-align: center; color: var(--ink-2); font-size: 13.5px; line-height: 1.6; margin: 0 0 24px; }
.cv-dest { color: var(--ink); font-weight: 700; }
.cv-code {
    width: 100%; text-align: center; font-size: 30px; font-weight: 700; letter-spacing: 14px;
    padding: 16px 12px 16px 26px; border-radius: 12px;
    background: var(--field); border: 1.5px solid var(--line); color: var(--ink);
    font-family: 'Inter', monospace; transition: border-color .18s, box-shadow .18s;
}
.cv-code:focus { outline: none; border-color: rgba(37, 99, 235, .6); box-shadow: 0 0 0 4px rgba(37, 99, 235, .16); }
.cv-code::placeholder { color: var(--ink-3); letter-spacing: 14px; }
.cv-btn {
    width: 100%; margin-top: 16px; padding: 13px; border: none; border-radius: 12px;
    background: var(--grad); color: #fff;
    font-weight: 700; font-size: 14.5px; cursor: pointer; font-family: inherit;
    box-shadow: 0 12px 26px -12px rgba(37, 99, 235, .75);
    transition: transform .15s, box-shadow .15s;
}
.cv-btn:hover { transform: translateY(-1px); box-shadow: 0 16px 30px -12px rgba(14, 165, 233, .7); }
.cv-btn:disabled { opacity: .55; cursor: not-allowed; transform: none; box-shadow: none; }
.cv-row { display: flex; justify-content: space-between; align-items: center; margin-top: 18px; gap: 12px; }
.cv-link {
    background: none; border: none; color: var(--ink-2); font-size: 13px; cursor: pointer;
    padding: 0; font-family: inherit;
}
.cv-link:hover:not(:disabled) { color: #2563eb; text-decoration: underline; }
html[data-theme="dark"] .cv-link:hover:not(:disabled) { color: #93c5fd; }
.cv-link:disabled { opacity: .45; cursor: not-allowed; }
.cv-alert { border-radius: 10px; padding: 11px 14px; font-size: 13px; margin-bottom: 18px; line-height: 1.55; }
.cv-bad  { background: #fff1f2; border: 1px solid #fecdd3; color: #be123c; }
.cv-good { background: #ecfdf5; border: 1px solid #a7f3d0; color: #047857; }
.cv-warn { background: #fffbeb; border: 1px solid #fde68a; color: #92400e; }
html[data-theme="dark"] .cv-bad  { background: rgba(220,38,38,.14); border-color: rgba(248,113,113,.3); color: #fca5a5; }
html[data-theme="dark"] .cv-good { background: rgba(22,163,74,.12); border-color: rgba(74,222,128,.28); color: #86efac; }
html[data-theme="dark"] .cv-warn { background: rgba(217,119,6,.14); border-color: rgba(251,191,36,.28); color: #fcd34d; }
.cv-foot { text-align: center; margin-top: 22px; color: var(--ink-3); font-size: 12px; }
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
