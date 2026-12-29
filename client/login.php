<?php
/**
 * The customer's door.
 *
 * Staff sign in at /login.php, which is a different job for a different person:
 * they know the system, they arrive every morning, and the page they want is a
 * username box and nothing else. A customer arrives perhaps twice a year, is
 * not sure an account exists for them, and has no idea what is behind the door.
 * So this page spends its left-hand side answering "what is in here and why
 * would I go in", and keeps the form on the right to one job at a time.
 *
 * The engine is includes/client_auth.php and is shared with nothing else here:
 * this file decides what is shown, never what is true. Three panes, because
 * the sign-up is in two steps -- details, then a code to the address on file --
 * and a pane that is not the one being used is not on the page at all.
 */
require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/../includes/images.php';
require_once __DIR__ . '/../includes/client_auth.php';
require_once __DIR__ . '/../includes/otp.php';
require_once __DIR__ . '/../modules/cars/_slug.php';

$db = getDB();

// Somebody already signed in has no business here.
if (!empty($_SESSION['_client'])) {
    header('Location: ' . BASE_URL . '/client/index.php');
    exit;
}

$portalOn = clientPortalEnabled();
$signupOn = clientPortalSelfSignup();

// The door is shut. Say so here rather than showing a form that cannot work.
if (!$portalOn) {
    header('Location: ' . BASE_URL . '/showroom/contact.php');
    exit;
}

$pane  = in_array(($_GET['pane'] ?? ''), ['signin', 'register'], true) ? $_GET['pane'] : 'signin';
$error = '';
$note  = '';
$email = '';
$name  = '';
$phone = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $do    = (string)($_POST['do'] ?? '');
    $email = trim((string)($_POST['email'] ?? ''));
    $name  = trim((string)($_POST['name'] ?? ''));
    $phone = trim((string)($_POST['phone'] ?? ''));

    if ($do === 'signin') {
        $r = clientPortalLogin($db, $email, (string)($_POST['password'] ?? ''));
        if ($r['ok']) {
            /* The password was right. If codes are on, that buys them the
               waiting room and nothing else — _client is not written here. */
            if (otpRequiredFor('client')) {
                otpPending('client', $r['client']);
                header('Location: ' . BASE_URL . '/client/verify.php');
                exit;
            }
            clientPortalSignIn($r['client']);
            header('Location: ' . BASE_URL . '/client/index.php');
            exit;
        }
        $pane  = 'signin';
        $error = $r['error'];

    } elseif ($do === 'register' || $do === 'resend') {
        $pass  = (string)($_POST['password'] ?? '');
        $pass2 = (string)($_POST['password_confirm'] ?? '');

        if ($do === 'register' && $pass !== $pass2) {
            $pane  = 'register';
            $error = 'The two passwords do not match.';
        } else {
            $r = clientPortalStart($db, $name, $email, $phone, $pass);
            if (!$r['ok']) {
                $pane  = 'register';
                $error = $r['error'];
            } else {
                $pane  = 'verify';
                $email = $r['email'];
                // Worded the same way whether or not that address is on file.
                // A stranger must not be able to learn who banks here by
                // watching which addresses get a different answer.
                $note  = 'If we can reach that address, a 6-digit code is on its way.';
                if (!$r['sent'] && ($r['error'] ?? '') !== '') {
                    $error = 'We could not send the code just now. Please call us and we will '
                           . 'set your access up by hand.';
                }
            }
        }

    } elseif ($do === 'verify') {
        $r = clientPortalVerify($db, $email, (string)($_POST['code'] ?? ''));
        if ($r['ok']) {
            clientPortalSignIn($r['client']);
            header('Location: ' . BASE_URL . '/client/index.php');
            exit;
        }
        $pane  = 'verify';
        $error = $r['error'];
    }
}

/* ── What is behind the door ─────────────────────────────────────────────────
   Named after the pages the portal actually has, so nothing here is a promise
   it does not keep -- and named only. Each of these used to carry a sentence
   explaining it, which is six sentences nobody reads on the way to a password
   box. A label and an icon say the same thing in a glance. */
$services = [
    ['fa-car-side',             'Your cars',            'blue'],
    ['fa-calendar-check',       'Book a service',       'sky'],
    ['fa-file-invoice-dollar',  'Invoices & payments',  'emerald'],
    ['fa-hand-holding-dollar',  'Finance & statements', 'amber'],
    ['fa-folder-open',          'Documents',            'cyan'],
    ['fa-bell',                 'Messages from us',     'rose'],
];
// Paying online, when M-Pesa is set up.
if (getSetting('mpesa_consumer_key', '') !== '' && getSetting('mpesa_shortcode', '') !== '' && getSetting('mpesa_callback_url', '') !== '') {
    array_splice($services, 3, 0, [['fa-mobile-screen-button', 'Pay with M-Pesa', 'emerald']]);
}

/* ── The latest cars, for the carousel ───────────────────────────────────────
   Only published stock with a photograph: a slide with nothing in it is worse
   than one slide fewer. */
$slides = [];
try {
    carSlugMigrate($db);
    $st = $db->query(
        "SELECT c.id, c.make, c.model, c.year, c.asking_price, c.offer_price,
                c.product_id, c.status, c.created_at,
                (SELECT file_path FROM car_images WHERE car_id = c.id AND is_primary = 1 LIMIT 1) AS primary_image
           FROM cars c
          WHERE c.show_on_website = 1
            AND c.car_type IN ('inventory','sale_on_behalf')
            AND (c.status IS NULL OR c.status NOT IN ('delivered','sold','in_transit'))
            AND EXISTS (SELECT 1 FROM car_images i WHERE i.car_id = c.id)
          ORDER BY c.created_at DESC, c.id DESC
          LIMIT 8"
    );
    $slides = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (\Throwable $e) {
    $slides = [];
}

$companyName = getSetting('company_name', 'Mascardi');
$brandWord   = trim(explode(' ', $companyName)[0] ?: 'Mascardi');
$wmV         = (int) @filemtime(BASE_PATH . '/assets/images/brand/wordmark-light.png');
$iconV       = (int) @filemtime(BASE_PATH . '/assets/images/icons/favicon.ico');
$waClean     = preg_replace('/\D+/', '', (string)getSetting('whatsapp_number', ''));
$coPhone     = trim((string)getSetting('company_phone', ''));
$coEmail     = trim((string)getSetting('company_email', ''));
?>
<!DOCTYPE html>
<html lang="en" data-theme="dark">
<head>
<?php /* Dark unless the customer picked light, here or in the portal (the same
         switch, kept in their browser). Set before anything paints. */ ?>
<script>
(function () {
    try { if (localStorage.getItem('mascardiClientTheme') === 'light') document.documentElement.setAttribute('data-theme', 'light'); } catch (e) {}
}());
</script>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title>Client Area — <?= e($companyName) ?></title>
<meta name="robots" content="noindex, nofollow">
<link rel="icon" href="<?= BASE_URL ?>/assets/images/icons/favicon.ico?v=<?= $iconV ?>" sizes="any">
<link rel="icon" type="image/png" sizes="32x32" href="<?= BASE_URL ?>/assets/images/icons/icon-32.png?v=<?= $iconV ?>">
<link rel="apple-touch-icon" href="<?= BASE_URL ?>/assets/images/icons/apple-touch-icon.png?v=<?= $iconV ?>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@300;400;500;600;700&display=swap" rel="stylesheet">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
<style>
/* ── The portal's own look ───────────────────────────────────────────────────
   The same two halves as the portal behind the door, in the system's colours:
   a navy panel lit in blue and sky (the portal's sidebar), and the form on a
   card. Dark by default like the portal, light when the customer picks it.
   One gradient (blue to sky) for the things to press, the same one the portal
   and the staff portals use. */
:root{
    --ink:#0f172a; --ink-2:#475569; --ink-3:#94a3b8;
    --line:#e5eaf3; --bg:#f3f6fb;
    --card:#ffffff; --soft:#f1f4f9; --field:#f8fafc; --field-line:#e5eaf3;
    --brand:#2563eb; --brand-rgb:37,99,235;
    --grad:linear-gradient(135deg,#1d4ed8 0%,#2563eb 48%,#0ea5e9 100%);
    --r:14px;
    --ease:cubic-bezier(.22,.61,.36,1);
}
html[data-theme="dark"]{
    --ink:#e6edf7; --ink-2:#9fb0c8; --ink-3:#66789a;
    --line:#1e2a44; --bg:#0a1020;
    --card:#111a2e; --soft:#0d1527; --field:#0d1527; --field-line:#243352;
    --brand:#60a5fa;
    color-scheme:dark;
}
*{box-sizing:border-box;margin:0;padding:0}
html,body{height:100%}
body{font-family:'Inter',system-ui,-apple-system,sans-serif;color:var(--ink);background:var(--bg);-webkit-font-smoothing:antialiased}
a{color:inherit}
::selection{background:rgba(37,99,235,.28)}
.t-blue{--t:96,165,250} .t-cyan{--t:34,211,238} .t-sky{--t:56,189,248} .t-emerald{--t:52,211,153} .t-amber{--t:251,191,36} .t-rose{--t:251,113,133}

.cl-wrap{min-height:100vh;min-height:100svh;display:grid;grid-template-columns:1.05fr .95fr}

/* ── Left: the portal's sidebar, grown into a panel ─────────────────────────── */
.cl-show{
    position:relative;overflow:hidden;display:flex;flex-direction:column;padding:44px 48px 38px;color:#e2e8f0;
    background:
        radial-gradient(760px 460px at 0% 0%, rgba(37,99,235,.50), transparent 65%),
        radial-gradient(640px 520px at 105% 105%, rgba(14,165,233,.30), transparent 62%),
        radial-gradient(500px 300px at 80% 20%, rgba(56,189,248,.12), transparent 70%),
        linear-gradient(165deg,#0a1224 0%,#0f1d3a 55%,#0b162e 100%);
}
.cl-show::before{
    content:'';position:absolute;inset:0;pointer-events:none;opacity:.35;
    background-image:linear-gradient(rgba(255,255,255,.05) 1px,transparent 1px),linear-gradient(90deg,rgba(255,255,255,.05) 1px,transparent 1px);
    background-size:36px 36px;
    -webkit-mask-image:radial-gradient(ellipse at 30% 30%,#000 10%,transparent 70%);mask-image:radial-gradient(ellipse at 30% 30%,#000 10%,transparent 70%);
}
.cl-show > *{position:relative;z-index:1}
.cl-mark{height:24px;width:auto;display:block}

.cl-lead{margin-top:auto;padding:0 0 26px;max-width:540px}
.cl-eyebrow{
    display:inline-flex;align-items:center;gap:9px;padding:6px 12px 6px 9px;border-radius:999px;margin-bottom:20px;
    font-size:11px;font-weight:700;letter-spacing:.16em;text-transform:uppercase;color:#bfdbfe;
    background:rgba(255,255,255,.07);border:1px solid rgba(255,255,255,.12);
}
.cl-eyebrow::before{content:'';width:8px;height:8px;border-radius:50%;background:var(--grad);box-shadow:0 0 12px rgba(56,189,248,.9)}
.cl-lead h1{font-size:clamp(32px,3.3vw,50px);font-weight:800;line-height:1.06;letter-spacing:-.03em;color:#fff}
.cl-lead h1 span{background:linear-gradient(90deg,#93c5fd,#7dd3fc 50%,#a5f3fc);-webkit-background-clip:text;background-clip:text;color:transparent}

.cl-services{display:flex;flex-wrap:wrap;gap:9px;padding:0 0 34px;max-width:580px;margin-bottom:auto}
.cl-svc{
    display:inline-flex;align-items:center;gap:9px;padding:7px 14px 7px 7px;border-radius:999px;
    background:rgba(255,255,255,.06);border:1px solid rgba(255,255,255,.1);
    font-size:12.5px;font-weight:600;color:#e2e8f0;
    transition:border-color .3s var(--ease),background .3s var(--ease),transform .3s var(--ease);
}
.cl-svc i{width:26px;height:26px;border-radius:50%;display:grid;place-items:center;font-size:11.5px;color:rgb(var(--t,147,197,253));background:rgba(var(--t,147,197,253),.16)}
.cl-svc:hover{border-color:rgba(var(--t,147,197,253),.5);background:rgba(var(--t,147,197,253),.1);transform:translateY(-1px)}

/* ── The carousel: cards standing in a room, lit in blue ───────────────────── */
.cl-carousel{margin-top:auto}
.cl-car-head{display:flex;align-items:baseline;justify-content:space-between;gap:16px;margin-bottom:14px}
.cl-car-head .h{font-size:11px;font-weight:700;letter-spacing:.16em;text-transform:uppercase;color:#94a3b8}
.cl-car-head a{font-size:12.5px;font-weight:600;color:#bfdbfe;text-decoration:none;transition:color .25s}
.cl-car-head a:hover{color:#fff}
.cl-vp{overflow:hidden;perspective:1500px;perspective-origin:50% 50%;padding:14px 0 4px}
.cl-track{display:flex;gap:18px;transform-style:preserve-3d;transition:transform .8s var(--ease);will-change:transform}
.cl-slide{
    flex:0 0 calc((100% - 36px) / 3);min-width:0;position:relative;border-radius:16px;overflow:hidden;text-decoration:none;color:#fff;
    background:linear-gradient(160deg,rgba(255,255,255,.08),rgba(255,255,255,.03));border:1px solid rgba(255,255,255,.1);
    transform-style:preserve-3d;
    transform:rotateY(var(--ry,0deg)) rotateX(var(--rx,0deg)) translateZ(var(--tz,0px)) scale(var(--sc,1));
    transition:transform .8s var(--ease),box-shadow .45s var(--ease),border-color .45s var(--ease),opacity .6s var(--ease);
    box-shadow:0 14px 34px rgba(2,6,23,.5);opacity:var(--op,1);
}
.cl-slide.lit{border-color:rgba(96,165,250,.38);box-shadow:0 0 0 1px rgba(96,165,250,.18),0 0 28px rgba(37,99,235,.3),0 18px 44px rgba(2,6,23,.55)}
.cl-slide:hover{border-color:rgba(147,197,253,.7);box-shadow:0 0 0 1px rgba(147,197,253,.4),0 0 40px rgba(37,99,235,.45),0 22px 52px rgba(2,6,23,.6)}
.cl-slide::after{content:'';position:absolute;top:0;left:12%;right:12%;height:1px;background:linear-gradient(90deg,transparent,#93c5fd,transparent);opacity:0;transition:opacity .45s var(--ease)}
.cl-slide.lit::after{opacity:.6}
.cl-slide .ph{position:relative;aspect-ratio:16/10;overflow:hidden;background:#0b1020}
.cl-slide .ph img{width:100%;height:100%;object-fit:cover;transition:transform 1s var(--ease)}
.cl-slide:hover .ph img{transform:scale(1.06)}
.cl-slide .ph::after{content:'';position:absolute;inset:0;background:linear-gradient(180deg,transparent 50%,rgba(10,18,36,.85))}
.cl-slide .tag{
    position:absolute;top:10px;left:10px;z-index:2;font-size:9.5px;font-weight:800;letter-spacing:.1em;text-transform:uppercase;
    padding:4px 9px;border-radius:999px;color:#fff;background:var(--grad);box-shadow:0 6px 16px rgba(37,99,235,.45);
}
.cl-slide .bd{padding:12px 14px 15px;position:relative;z-index:2}
.cl-slide .nm{font-size:13px;font-weight:700;line-height:1.35;margin-bottom:5px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.cl-slide .pr{font-size:14.5px;font-weight:800;color:#fff;font-variant-numeric:tabular-nums}
.cl-slide .pr small{font-size:10px;color:#93c5fd;font-weight:700;letter-spacing:.06em}
.cl-dots{display:flex;gap:7px;margin-top:18px}
.cl-dots button{width:22px;height:4px;border-radius:99px;border:none;padding:0;cursor:pointer;background:rgba(255,255,255,.18);transition:background .35s var(--ease),width .35s var(--ease)}
.cl-dots button.on{width:34px;background:var(--grad)}
@media (prefers-reduced-motion: reduce){ .cl-track,.cl-slide,.cl-slide .ph img{transition:none} .cl-slide{transform:none} }

/* ── Right: the page, the form on a card (dark or light) ──────────────────── */
.cl-form-side{
    display:flex;align-items:center;justify-content:center;padding:48px 40px;position:relative;overflow:hidden;
    background:
        radial-gradient(700px 420px at 110% -10%, rgba(37,99,235,.14), transparent 60%),
        radial-gradient(600px 400px at -10% 110%, rgba(14,165,233,.12), transparent 60%),
        var(--bg);
}
.cl-card{
    width:100%;max-width:430px;position:relative;z-index:1;padding:34px 34px 28px;border-radius:26px;
    background:var(--card);border:1px solid var(--line);box-shadow:0 30px 70px -30px rgba(15,23,42,.28),0 2px 8px rgba(15,23,42,.04);
    animation:clIn .55s var(--ease) both;
}
html[data-theme="dark"] .cl-card{box-shadow:0 30px 70px -30px rgba(0,0,0,.7),0 2px 8px rgba(0,0,0,.3)}
/* The light/dark switch, top right of the form side. */
.cl-theme{
    position:absolute;top:18px;right:18px;z-index:2;width:40px;height:40px;border-radius:12px;display:grid;place-items:center;cursor:pointer;
    border:1px solid var(--line);background:var(--card);color:var(--ink-2);font-size:15px;transition:color .2s,border-color .2s;
}
.cl-theme:hover{color:var(--brand);border-color:rgba(var(--brand-rgb),.45)}
.cl-theme .fa-sun{display:none}
html[data-theme="dark"] .cl-theme .fa-sun{display:inline-block;color:#fbbf24}
html[data-theme="dark"] .cl-theme .fa-moon{display:none}
.cl-card::before{content:'';position:absolute;left:26px;right:26px;top:-1px;height:3px;border-radius:0 0 3px 3px;background:var(--grad)}
@keyframes clIn{from{opacity:0;transform:translateY(10px)}to{opacity:1;transform:none}}
.cl-back{display:inline-flex;align-items:center;gap:8px;font-size:12.5px;font-weight:600;color:var(--ink-3);text-decoration:none;margin-bottom:22px;transition:color .25s var(--ease)}
.cl-back:hover{color:var(--brand)}
.cl-card h2{font-size:27px;font-weight:800;letter-spacing:-.025em;margin-bottom:6px;color:var(--ink)}
.cl-card .sub{font-size:13.5px;color:var(--ink-2);line-height:1.6;margin-bottom:22px}

.cl-tabs{display:flex;gap:4px;padding:4px;margin-bottom:22px;border-radius:14px;background:var(--soft);border:1px solid var(--line)}
.cl-tabs a{flex:1;text-align:center;padding:9px 4px;border-radius:10px;font-size:13px;font-weight:700;color:var(--ink-2);text-decoration:none;transition:color .25s var(--ease),background .25s var(--ease),box-shadow .25s var(--ease)}
.cl-tabs a:hover{color:var(--ink)}
.cl-tabs a.on{color:var(--brand);background:var(--card);box-shadow:0 2px 8px rgba(15,23,42,.08)}
html[data-theme="dark"] .cl-tabs a.on{color:#fff;background:var(--grad);box-shadow:0 6px 16px rgba(37,99,235,.35)}

.cl-field{margin-bottom:15px}
.cl-field label{display:block;font-size:12px;font-weight:700;color:var(--ink-2);margin-bottom:7px}
.cl-field input{
    width:100%;min-width:0;border:1.5px solid var(--field-line);border-radius:12px;padding:12px 14px;font-size:14.5px;font-family:inherit;color:var(--ink);
    background:var(--field);outline:none;transition:border-color .25s var(--ease),box-shadow .25s var(--ease),background .25s var(--ease);
}
.cl-field input:focus{border-color:rgba(var(--brand-rgb),.6);background:var(--card);box-shadow:0 0 0 4px rgba(var(--brand-rgb),.14)}
.cl-field input::placeholder{color:var(--ink-3)}
.cl-field input:-webkit-autofill,.cl-field input:-webkit-autofill:focus{-webkit-text-fill-color:var(--ink);-webkit-box-shadow:0 0 0 1000px var(--field) inset;caret-color:var(--ink)}
.cl-pw{position:relative}
.cl-pw input{padding-right:46px}
.cl-pw button{position:absolute;right:5px;top:50%;transform:translateY(-50%);border:none;background:none;cursor:pointer;color:var(--ink-3);padding:8px 10px;font-size:14px;line-height:1;transition:color .2s var(--ease)}
.cl-pw button:hover{color:var(--brand)}
.cl-row{display:grid;grid-template-columns:1fr 1fr;gap:15px}
.cl-row > *{min-width:0}

.cl-submit{
    width:100%;border:none;border-radius:14px;padding:14px 20px;margin-top:8px;cursor:pointer;font-family:inherit;
    font-size:14.5px;font-weight:800;color:#fff;background:var(--grad);background-size:140% 140%;
    box-shadow:0 14px 30px -12px rgba(37,99,235,.75),inset 0 1px 0 rgba(255,255,255,.25);
    transition:box-shadow .3s var(--ease),transform .15s var(--ease),background-position .5s var(--ease);
}
.cl-submit:hover{background-position:100% 0;box-shadow:0 18px 36px -12px rgba(14,165,233,.65),inset 0 1px 0 rgba(255,255,255,.25)}
.cl-submit:active{transform:translateY(1px)}

.cl-note,.cl-error{font-size:13px;line-height:1.55;padding:11px 14px;border-radius:12px;margin-bottom:18px;border:1px solid}
.cl-error{background:#fff1f2;border-color:#fecdd3;color:#be123c}
.cl-note{background:#ecfdf5;border-color:#a7f3d0;color:#047857}
html[data-theme="dark"] .cl-error{background:rgba(244,63,94,.12);border-color:rgba(244,63,94,.3);color:#fda4af}
html[data-theme="dark"] .cl-note{background:rgba(16,185,129,.12);border-color:rgba(16,185,129,.3);color:#6ee7b7}
.cl-aside{font-size:13px;color:var(--ink-2);line-height:1.7;margin-top:18px;text-align:center}
.cl-aside a{color:var(--brand);font-weight:700;text-decoration:none}
.cl-aside a:hover{text-decoration:underline}
.cl-help{margin-top:24px;padding-top:18px;border-top:1px dashed var(--line);font-size:12.5px;color:var(--ink-3);line-height:1.8}
.cl-help a{color:var(--ink-2);text-decoration:none;font-weight:600;transition:color .2s var(--ease)}
.cl-help a:hover{color:var(--brand)}
.cl-contact{display:flex;flex-wrap:wrap;gap:8px;margin-top:8px}
.cl-contact a{display:inline-flex;align-items:center;gap:7px;white-space:nowrap;padding:6px 11px;border-radius:999px;background:var(--soft);border:1px solid var(--line)}
.cl-contact a:hover{border-color:rgba(var(--brand-rgb),.4)}
.cl-contact i{font-size:12px;color:var(--brand)}
.cl-contact a .fa-whatsapp{color:#16a34a}
.cl-code{letter-spacing:.5em;text-align:center;font-size:22px !important;font-weight:800;font-variant-numeric:tabular-nums}

/* ── Narrower: the form first on a phone ─────────────────────────────────── */
@media (max-width: 1100px){
    .cl-slide{flex:0 0 calc((100% - 18px) / 2)}
    .cl-show{padding:34px 34px 30px}
    .cl-form-side{padding:40px 26px}
}
@media (max-width: 860px){
    .cl-wrap{grid-template-columns:1fr}
    .cl-show{order:2;min-height:0}
    .cl-form-side{order:1;padding:28px 16px 34px;min-height:0}
    .cl-mark{margin-bottom:26px}
    .cl-lead{padding:0 0 24px}
    .cl-carousel{margin-top:30px}
    .cl-vp{perspective:900px}
}
@media (max-width: 560px){
    .cl-card{padding:28px 20px 22px;border-radius:22px}
    .cl-show{padding:30px 18px 28px}
    .cl-row{grid-template-columns:1fr;gap:0}
}
@media (max-width: 400px){ .cl-slide{flex:0 0 100%} }
</style>
</head>
<body>

<div class="cl-wrap">

    <!-- ── What is behind the door ─────────────────────────────────────── -->
    <section class="cl-show">
        <a href="<?= BASE_URL ?>/showroom/" aria-label="<?= e($companyName) ?>">
            <img class="cl-mark" src="<?= BASE_URL ?>/assets/images/brand/wordmark-light.png?v=<?= $wmV ?>"
                 width="1400" height="172" alt="<?= e($companyName) ?>">
        </a>

        <?php /* The heading, and nothing under it. The paragraph that used to
                 sit here said what the six labels below it already say. */ ?>
        <div class="cl-lead">
            <div class="cl-eyebrow">Client Area</div>
            <h1>Welcome to your<br><span>client area.</span></h1>
        </div>

        <div class="cl-services">
            <?php foreach ($services as [$icon, $title, $tone]): ?>
            <span class="cl-svc t-<?= e($tone) ?>"><i class="fa <?= e($icon) ?>"></i><?= e($title) ?></span>
            <?php endforeach; ?>
        </div>

        <?php if ($slides): ?>
        <div class="cl-carousel">
            <div class="cl-car-head">
                <div class="h">Latest in the showroom</div>
                <a href="<?= BASE_URL ?>/showroom/vehicles.php">See all stock &rarr;</a>
            </div>
            <div class="cl-vp">
                <div class="cl-track" id="clTrack">
                    <?php foreach ($slides as $s):
                        // Reserved cars look like any other here, as on the website.
                        $isNew      = !empty($s['created_at']) && strtotime((string)$s['created_at']) > strtotime('-30 days');
                        $ask        = (float)($s['asking_price'] ?? 0);
                        $offer      = (float)($s['offer_price'] ?? 0);
                        $price      = $offer > 0 ? $offer : $ask;
                        $img        = imgFallbackUrl('cars', (string)$s['primary_image'], 480);
                        $srcset     = imgSrcset('cars', (string)$s['primary_image']);
                    ?>
                    <a class="cl-slide" href="<?= e(carUrl($db, $s)) ?>">
                        <div class="ph">
                            <?php if ($isNew): ?><span class="tag">Just in</span><?php endif; ?>
                            <img src="<?= e($img) ?>"
                                 <?php if ($srcset !== ''): ?>srcset="<?= e($srcset) ?>" sizes="240px"<?php endif; ?>
                                 width="480" height="300" loading="lazy" decoding="async"
                                 alt="<?= e(trim($s['make'] . ' ' . $s['model'])) ?>">
                        </div>
                        <div class="bd">
                            <div class="nm"><?= e(trim(($s['year'] ? $s['year'] . ' ' : '') . $s['make'] . ' ' . $s['model'])) ?></div>
                            <div class="pr">
                                <?php if ($price > 0): ?>
                                    <small>KES</small> <?= number_format($price) ?>
                                <?php else: ?>
                                    <small>Price on request</small>
                                <?php endif; ?>
                            </div>
                        </div>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="cl-dots" id="clDots" aria-label="Choose a page of vehicles"></div>
        </div>
        <?php endif; ?>
    </section>

    <!-- ── The form ────────────────────────────────────────────────────── -->
    <section class="cl-form-side">
        <button type="button" class="cl-theme" id="clTheme" aria-label="Switch between dark and light" title="Dark or light">
            <i class="fa fa-moon"></i><i class="fa fa-sun"></i>
        </button>
        <div class="cl-card">
            <a class="cl-back" href="<?= BASE_URL ?>/showroom/">
                <i class="fa fa-arrow-left"></i> Back to the showroom
            </a>

            <?php /* A line each. The register step keeps its one sentence
                     because it is the one that stops people making a second
                     account beside the one they already have. */ ?>
            <?php if ($pane === 'verify'): ?>
                <h2>Check your email</h2>
                <p class="sub">A 6-digit code is on its way to <strong><?= e($email) ?></strong>.</p>
            <?php elseif ($pane === 'register'): ?>
                <h2>Create your account</h2>
                <p class="sub">Use the address we already have for you and your history comes with it.</p>
            <?php else: ?>
                <h2>Sign in</h2>
                <p class="sub">Your vehicles, invoices and documents.</p>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
                <div class="cl-error"><i class="fa fa-circle-exclamation me-1"></i> <?= e($error) ?></div>
            <?php endif; ?>
            <?php if ($note !== ''): ?>
                <div class="cl-note"><i class="fa fa-envelope-circle-check me-1"></i> <?= e($note) ?></div>
            <?php endif; ?>

            <?php if ($pane !== 'verify' && $signupOn): ?>
            <div class="cl-tabs">
                <a href="?pane=signin"   class="<?= $pane === 'signin'   ? 'on' : '' ?>">Sign in</a>
                <a href="?pane=register" class="<?= $pane === 'register' ? 'on' : '' ?>">Register</a>
            </div>
            <?php endif; ?>

            <?php if ($pane === 'signin'): ?>
            <form method="POST" autocomplete="on">
                <input type="hidden" name="do" value="signin">
                <div class="cl-field">
                    <label for="clEmail">Email address</label>
                    <input id="clEmail" type="email" name="email" required autofocus
                           autocomplete="email" value="<?= e($email) ?>" placeholder="you@example.com">
                </div>
                <div class="cl-field">
                    <label for="clPass">Password</label>
                    <div class="cl-pw">
                        <input id="clPass" type="password" name="password" required
                               autocomplete="current-password" placeholder="Your password">
                        <button type="button" class="js-eye" data-for="clPass" aria-label="Show password">
                            <i class="fa fa-eye"></i>
                        </button>
                    </div>
                </div>
                <button class="cl-submit" type="submit">Sign in to my account</button>
            </form>
            <?php if ($signupOn): ?>
            <div class="cl-aside">
                First time here? <a href="?pane=register">Create an account</a>
            </div>
            <?php endif; ?>

            <?php elseif ($pane === 'register'): ?>
            <form method="POST" autocomplete="on">
                <input type="hidden" name="do" value="register">
                <div class="cl-field">
                    <label for="clName">Full name</label>
                    <input id="clName" type="text" name="name" required autofocus
                           autocomplete="name" value="<?= e($name) ?>" placeholder="e.g. John Kamau">
                </div>
                <div class="cl-row">
                    <div class="cl-field">
                        <label for="clRegEmail">Email address</label>
                        <input id="clRegEmail" type="email" name="email" required
                               autocomplete="email" value="<?= e($email) ?>" placeholder="you@example.com">
                    </div>
                    <div class="cl-field">
                        <label for="clPhone">Phone</label>
                        <input id="clPhone" type="tel" name="phone"
                               autocomplete="tel" value="<?= e($phone) ?>" placeholder="07XX XXX XXX">
                    </div>
                </div>
                <div class="cl-field">
                    <label for="clRegPass">Password <span style="text-transform:none;letter-spacing:0;font-weight:500">(at least 8 characters)</span></label>
                    <div class="cl-pw">
                        <input id="clRegPass" type="password" name="password" required minlength="8"
                               autocomplete="new-password" placeholder="Choose a password">
                        <button type="button" class="js-eye" data-for="clRegPass" aria-label="Show password">
                            <i class="fa fa-eye"></i>
                        </button>
                    </div>
                </div>
                <div class="cl-field">
                    <label for="clRegPass2">Confirm password</label>
                    <input id="clRegPass2" type="password" name="password_confirm" required minlength="8"
                           autocomplete="new-password" placeholder="Type it again">
                </div>
                <button class="cl-submit" type="submit">Send me a code</button>
            </form>
            <div class="cl-aside">
                Already have an account? <a href="?pane=signin">Sign in</a>
            </div>

            <?php else: /* verify */ ?>
            <form method="POST" autocomplete="off">
                <input type="hidden" name="do" value="verify">
                <input type="hidden" name="email" value="<?= e($email) ?>">
                <div class="cl-field">
                    <label for="clCode">6-digit code</label>
                    <input id="clCode" class="cl-code" type="text" name="code" required autofocus
                           inputmode="numeric" pattern="[0-9]*" maxlength="6" placeholder="------">
                </div>
                <button class="cl-submit" type="submit">Finish and sign in</button>
            </form>
            <div class="cl-aside">
                Nothing arrived? <a href="?pane=register">Start again</a> and we will send another.
            </div>
            <?php endif; ?>

            <?php /* Somebody who cannot get in has no other way through, and
                     "contact your administrator" means nothing to a customer.
                     These are the details they actually need, and each one is
                     a link rather than a number to copy out by hand. */ ?>
            <div class="cl-help">
                Staff sign in <a href="<?= BASE_URL ?>/login.php">over here</a>.
                <?php if ($coPhone !== '' || $coEmail !== '' || $waClean !== ''): ?>
                <br>Trouble getting in?
                <span class="cl-contact">
                    <?php if ($waClean !== ''): ?>
                    <a href="https://wa.me/<?= e($waClean) ?>" target="_blank" rel="noopener">
                        <i class="fa-brands fa-whatsapp"></i> WhatsApp</a>
                    <?php endif; ?>
                    <?php if ($coPhone !== ''): ?>
                    <a href="tel:<?= e(preg_replace('/[^0-9+]/', '', $coPhone)) ?>">
                        <i class="fa fa-phone"></i> <?= e($coPhone) ?></a>
                    <?php endif; ?>
                    <?php if ($coEmail !== ''): ?>
                    <a href="mailto:<?= e($coEmail) ?>">
                        <i class="fa fa-envelope"></i> <?= e($coEmail) ?></a>
                    <?php endif; ?>
                </span>
                <?php endif; ?>
            </div>
        </div>
    </section>
</div>

<script>
(function () {
    'use strict';

    /* Dark or light: the same choice as inside the portal, kept in this browser. */
    var themeBtn = document.getElementById('clTheme');
    if (themeBtn) themeBtn.addEventListener('click', function () {
        var root = document.documentElement;
        var next = root.getAttribute('data-theme') === 'light' ? 'dark' : 'light';
        root.setAttribute('data-theme', next);
        try { localStorage.setItem('mascardiClientTheme', next); } catch (e) {}
    });

    /* Show the password. People mistype a password they cannot see, and then
       cannot tell a typo from a forgotten password -- which is when they give
       up and telephone. */
    document.querySelectorAll('.js-eye').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = document.getElementById(btn.getAttribute('data-for'));
            if (!input) return;
            var showing = input.type === 'text';
            input.type = showing ? 'password' : 'text';
            btn.querySelector('i').className = showing ? 'fa fa-eye' : 'fa fa-eye-slash';
            btn.setAttribute('aria-label', showing ? 'Show password' : 'Hide password');
            input.focus();
        });
    });

    /* ── The carousel ─────────────────────────────────────────────────────
       It moves a page at a time rather than a card, so a card is never cut in
       half at the edge, and a page is however many cards actually fit -- which
       changes with the window, so it is measured rather than assumed.

       It stops while the pointer is on it, while the tab is in the background
       (an animation nobody is watching is just battery), and entirely for
       anybody who has asked their system for less motion. */
    var track = document.getElementById('clTrack');
    var dots  = document.getElementById('clDots');
    if (!track || !track.children.length) return;

    var slides = [].slice.call(track.children);
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var page = 0, pages = 1, timer = null, hovering = false;

    function perPage() {
        var vp = track.parentElement.clientWidth;
        var w  = slides[0].getBoundingClientRect().width;
        var gap = parseFloat(getComputedStyle(track).gap) || 0;
        return Math.max(1, Math.round((vp + gap) / (w + gap)));
    }

    function layout() {
        var per = perPage();
        pages = Math.max(1, Math.ceil(slides.length / per));
        if (page >= pages) page = pages - 1;
        dots.innerHTML = '';
        if (pages > 1) {
            for (var i = 0; i < pages; i++) {
                var b = document.createElement('button');
                b.type = 'button';
                b.setAttribute('aria-label', 'Vehicles, page ' + (i + 1) + ' of ' + pages);
                b.addEventListener('click', (function (n) {
                    return function () { page = n; render(); restart(); };
                }(i)));
                dots.appendChild(b);
            }
        }
        render();
    }

    function render() {
        var per = perPage();
        var firstIndex = Math.min(page * per, slides.length - 1);
        var first = slides[firstIndex];
        // Measured from the rail itself rather than computed from widths, so a
        // rounding difference cannot accumulate across pages.
        var x = first.offsetLeft - track.offsetLeft;
        track.style.transform = 'translateX(' + (-x) + 'px)';
        [].slice.call(dots.children).forEach(function (d, i) {
            d.className = i === page ? 'on' : '';
        });
        depth(firstIndex, per);
    }

    /* ── Depth ────────────────────────────────────────────────────────────
       The rail is in perspective, so the cards can stand at an angle to it.
       Whatever is on the page you are looking at faces you and is lit; the
       cards either side of it turn away and sit back, which is what gives the
       row its depth rather than a drop shadow pretending to.

       The angle is signed by which side of the page a card is on, so the two
       edges lean towards the middle and the row reads as curved. */
    function depth(firstIndex, per) {
        var lastIndex = firstIndex + per - 1;
        var mid = (per - 1) / 2;          // the middle seat of the page
        slides.forEach(function (card, i) {
            var onPage = i >= firstIndex && i <= lastIndex;
            var ry, tz;
            if (onPage) {
                // Within the page the row is a shallow curve: the middle card
                // faces you, the ones beside it turn in towards it and sit
                // back a little. This is what makes the rail read as standing
                // in a room; the cards off the page only confirm it.
                var seat = (i - firstIndex) - mid;
                ry = seat * -7;
                tz = -Math.abs(seat) * 22;
            } else {
                var offset = i < firstIndex ? i - firstIndex : i - lastIndex;
                // Clamped: a card eight along should not be turned eight times
                // as far as the one next door.
                var lean = Math.max(-2, Math.min(2, offset));
                ry = lean * -14;
                tz = -90 - Math.abs(lean) * 28;
            }
            card.style.setProperty('--ry', ry.toFixed(2) + 'deg');
            card.style.setProperty('--rx', '0deg');
            card.style.setProperty('--tz', tz.toFixed(0) + 'px');
            card.style.setProperty('--sc', onPage ? 1 : 0.93);
            card.style.setProperty('--op', onPage ? 1 : 0.38);
            card.classList.toggle('lit', onPage);
        });
    }

    function tick() { page = (page + 1) % pages; render(); }
    function restart() {
        if (timer) clearInterval(timer);
        if (reduce || pages < 2) return;
        timer = setInterval(function () { if (!hovering && !document.hidden) tick(); }, 4200);
    }

    track.addEventListener('mouseenter', function () { hovering = true; });
    track.addEventListener('mouseleave', function () { hovering = false; });
    document.addEventListener('visibilitychange', function () { if (!document.hidden) restart(); });

    /* The card under the pointer leans towards it. Small -- six degrees at the
       corner -- because the point is that the card has a surface, not that it
       is a toy. Pointer events only, so a finger scrolling past a card on a
       phone does not leave it stuck at an angle. */
    if (!reduce && window.matchMedia && window.matchMedia('(hover: hover)').matches) {
        slides.forEach(function (card) {
            card.addEventListener('mousemove', function (e) {
                var r = card.getBoundingClientRect();
                var dx = (e.clientX - r.left) / r.width  - 0.5;
                var dy = (e.clientY - r.top)  / r.height - 0.5;
                card.style.setProperty('--ry', (dx * 12).toFixed(2) + 'deg');
                card.style.setProperty('--rx', (-dy * 8).toFixed(2) + 'deg');
                card.style.setProperty('--tz', '26px');
            });
            card.addEventListener('mouseleave', function () {
                card.style.setProperty('--rx', '0deg');
                render();            // back to wherever the page says it belongs
            });
        });
    }

    var resizeTimer = null;
    window.addEventListener('resize', function () {
        clearTimeout(resizeTimer);
        resizeTimer = setTimeout(layout, 150);
    });

    layout();
    restart();
}());
</script>
</body>
</html>
