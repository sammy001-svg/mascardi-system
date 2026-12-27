<?php
/**
 * Where a customer stops Karl's automatic messages (_automsg.php), from the
 * link at the foot of every automatic e-mail.
 *
 * No login: a customer has none. The link names the lead and carries a
 * signature only this install can make, so it cannot be turned into a link for
 * somebody else. Opening the link only asks; the button does it, because mail
 * scanners open every link in an e-mail and would otherwise unsubscribe people
 * who never clicked.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_automsg.php';

$db     = getDB();
amSchema($db);
$leadId = (int)($_POST['l'] ?? $_GET['l'] ?? 0);
$token  = (string)($_POST['t'] ?? $_GET['t'] ?? '');
$valid  = amVerify($db, $leadId, $token);
$state  = $valid ? 'ask' : 'invalid';

if ($valid) {
    try {
        $st = $db->prepare("SELECT auto_msg_optout FROM crm_leads WHERE id = ?");
        $st->execute([$leadId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) $state = 'invalid';
        elseif (!empty($row['auto_msg_optout'])) $state = 'done';
    } catch (\Throwable $e) { $state = 'invalid'; }
}
if ($state === 'ask' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    amOptOut($db, $leadId, true, 'email');
    $state = 'done';
}

$co   = (string)getSetting('company_name', 'Mascardi');
$cc   = function_exists('companyContact') ? companyContact() : ['phone' => '', 'email' => ''];
$logo = function_exists('companyLogo') ? companyLogo() : ['exists' => false, 'url' => ''];
$h    = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex');
if ($state === 'invalid') http_response_code(404);
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= $h($co) ?> — E-mail preferences</title>
<style>
* { box-sizing: border-box; }
body { margin: 0; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 24px;
       font-family: Inter, 'Helvetica Neue', Arial, sans-serif; color: #0f172a; background: #f1f5f9; }
.card { width: 100%; max-width: 460px; background: #fff; border-radius: 18px; overflow: hidden; box-shadow: 0 18px 50px rgba(15, 23, 42, .14); }
.top { background: linear-gradient(135deg, #1d4ed8, #2563eb); padding: 24px 28px; color: #fff; }
.top img { height: 42px; max-width: 220px; display: block; }
.top b { font-size: 20px; letter-spacing: .12em; text-transform: uppercase; }
.rule { height: 4px; background: #60a5fa; }
.body { padding: 28px; }
h1 { margin: 0 0 10px; font-size: 20px; }
p { margin: 0 0 14px; font-size: 15px; line-height: 1.6; color: #475569; }
button { width: 100%; height: 48px; border: 0; border-radius: 12px; font: 700 15px Inter, Arial, sans-serif; cursor: pointer; color: #fff;
         background: #2563eb; }
button:hover { background: #1d4ed8; }
.foot { padding: 14px 28px 22px; font-size: 13px; color: #94a3b8; border-top: 1px solid #e2e8f0; }
.foot a { color: #1d4ed8; }
</style>
</head>
<body>
<main class="card">
    <div class="top"><?php if (!empty($logo['exists'])): ?><img src="<?= $h($logo['url']) ?>" alt="<?= $h($co) ?>"><?php else: ?><b><?= $h($co) ?></b><?php endif; ?></div>
    <div class="rule"></div>
    <div class="body">
        <?php if ($state === 'ask'): ?>
        <h1>Stop these messages?</h1>
        <p>We will stop sending you our automatic e-mails and WhatsApp messages. If you are speaking to one of our team about a car, they can still reply to you.</p>
        <form method="POST">
            <input type="hidden" name="l" value="<?= (int)$leadId ?>">
            <input type="hidden" name="t" value="<?= $h($token) ?>">
            <button type="submit">Yes, stop the messages</button>
        </form>
        <?php elseif ($state === 'done'): ?>
        <h1>Done</h1>
        <p>You will not receive any more automatic messages from <?= $h($co) ?>. Thank you for letting us know.</p>
        <?php else: ?>
        <h1>This link does not work</h1>
        <p>It may have been copied incompletely. Reply to any of our e-mails with the word STOP and we will take care of it.</p>
        <?php endif; ?>
    </div>
    <div class="foot">
        <?= $h($co) ?><?php if (!empty($cc['phone'])): ?> · <?= $h($cc['phone']) ?><?php endif; ?><?php if (!empty($cc['email'])): ?> · <a href="mailto:<?= $h($cc['email']) ?>"><?= $h($cc['email']) ?></a><?php endif; ?>
    </div>
</main>
</body>
</html>
