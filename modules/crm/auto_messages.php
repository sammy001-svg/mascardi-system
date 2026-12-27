<?php
/**
 * Karl's automatic messages to leads (_automsg.php): what goes out, to whom,
 * and how it went.
 *
 *   · whether it is on, and anything stopping it (WhatsApp not connected,
 *     e-mail not set up, outside the sending hours, the daily limit);
 *   · the two messages, as the customer will see them: the welcome a day after
 *     a lead is entered, and the check-in every 14 days while a lead is Hot,
 *     Lukewarm or Cold; their wording, e-mail subject lines and switches;
 *   · the sending rules: channels, hours, Sundays, the daily limit, the opt-out
 *     line, and the address links in e-mails point to;
 *   · who is due now, the latest sends with what WhatsApp and the mail server
 *     said, and the leads who asked not to be messaged.
 *
 * The general manager, the sales manager and the administrators see it; the
 * general manager and the administrators change it, send a pass now, or send
 * themselves a test.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../workshop/_shell.php';
require_once __DIR__ . '/../finance/_shell.php';
require_once __DIR__ . '/_shell.php';
require_once __DIR__ . '/_compliance.php';
require_once __DIR__ . '/_automsg.php';
requireLogin();
if (!crmcCanView()) {
    setFlash('error', 'Automatic messages are managed by the general manager, the sales manager and the administrators.');
    redirect(BASE_URL . '/index.php');
}

$db = getDB();
amSchema($db);
$self      = BASE_URL . '/modules/crm/auto_messages.php';
$canManage = crmcCanManage();
$me        = authUser();

/* ── Changes ──────────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    if (!$canManage) {
        setFlash('danger', 'Only the general manager or an administrator can change the automatic messages.');
        redirect($self);
    }
    $act = (string)($_POST['act'] ?? '');

    if ($act === 'save') {
        $was = amSettings();
        $d   = amDefaults();
        $on  = !empty($_POST['enabled']);
        $num = static fn(string $k, int $def, int $min, int $max): string => (string)max($min, min($max, (int)($_POST[$k] ?? $def)));
        // Wording left as the standard is stored blank, so it follows the standard.
        $txt = static function (string $k) use ($d): string {
            $v = trim(str_replace("\r\n", "\n", (string)($_POST[$k] ?? '')));
            return $v === $d[$k] ? '' : mb_substr($v, 0, 1500);
        };
        $from = (int)$num('hours_from', 8, 0, 23);
        $to   = (int)$num('hours_to', 19, 1, 24);
        if ($to <= $from) $to = min(24, $from + 1);
        $url = rtrim(trim((string)($_POST['public_url'] ?? '')), '/');
        if ($url !== '' && !preg_match('~^https?://[^\s/]+~i', $url)) $url = 'https://' . ltrim($url, '/');

        $put = [
            'enabled'         => $on ? '1' : '0',
            'wa'              => !empty($_POST['wa']) ? '1' : '0',
            'email'           => !empty($_POST['email']) ? '1' : '0',
            'welcome_on'      => !empty($_POST['welcome_on']) ? '1' : '0',
            'checkin_on'      => !empty($_POST['checkin_on']) ? '1' : '0',
            'checkin_days'    => $num('checkin_days', 14, 7, 90),
            'hours_from'      => (string)$from,
            'hours_to'        => (string)$to,
            'sundays'         => !empty($_POST['sundays']) ? '1' : '0',
            'daily_cap'       => $num('daily_cap', 60, 1, 500),
            'optout_line'     => !empty($_POST['optout_line']) ? '1' : '0',
            'welcome_text'    => $txt('welcome_text'),
            'welcome_subject' => $txt('welcome_subject'),
            'checkin_text'    => $txt('checkin_text'),
            'checkin_subject' => $txt('checkin_subject'),
            'optout_text'     => $txt('optout_text'),
            'public_url'      => $url,
        ];
        foreach ($put as $k => $v) amPut($db, 'crm_auto_' . $k, $v);
        // The welcome is for leads entered from now on (and yesterday's), not
        // for everybody already in the system.
        if ($on && !$was['enabled']) amPut($db, 'crm_auto_since', (string)amClock($db)['now']);

        logActivity('update', 'settings', 0, 'Automatic messages to leads: ' . ($on ? 'on' : 'off')
            . ', welcome ' . ($put['welcome_on'] === '1' ? 'on' : 'off') . ', check-in every ' . $put['checkin_days'] . ' days ' . ($put['checkin_on'] === '1' ? 'on' : 'off')
            . ', ' . $put['hours_from'] . ':00–' . $put['hours_to'] . ':00, at most ' . $put['daily_cap'] . ' a day');
        setFlash('success', $on
            ? ($was['enabled'] ? 'Saved.' : 'Switched on. Karl starts with the leads that are due at the next sending window; new leads get the welcome a day after they are entered.')
            : 'Saved. Automatic messages are switched off: nothing will be sent.');
        redirect($self);
    }

    if ($act === 'run') {
        $r = amRun($db, false, 6);
        logActivity('update', 'crm_auto_messages', 0, 'Automatic messages to leads: a pass started by hand, ' . (int)$r['sent'] . ' sent');
        if (empty($r['ran'])) {
            setFlash('warning', 'Nothing sent. ' . $r['reason']);
        } else {
            $bits = array_filter([
                $r['sent'] ? $r['sent'] . ' sent' : '',
                $r['failed'] ? $r['failed'] . ' failed' : '',
                $r['held'] ? $r['held'] . ' held back (mid-conversation)' : '',
                $r['skipped'] ? $r['skipped'] . ' with no way to reach them' : '',
                $r['optedOut'] ? $r['optedOut'] . ' had asked us to stop' : '',
            ]);
            setFlash($r['failed'] && !$r['sent'] ? 'warning' : 'success',
                ($bits ? ucfirst(implode(', ', $bits)) . '.' : 'Nobody is due right now.') . ($r['reason'] !== '' ? ' ' . $r['reason'] : ''));
        }
        redirect($self);
    }

    if ($act === 'test') {
        $phone = trim((string)($_POST['test_phone'] ?? ''));
        $email = trim((string)($_POST['test_email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $email = '';
        if ($phone === '' && $email === '') {
            setFlash('warning', 'Give a phone number or an e-mail address to send the test to.');
            redirect($self);
        }
        $lines = amSendTest(amSettings(), $phone, $email, trim((string)($_POST['test_name'] ?? '')));
        logActivity('update', 'crm_auto_messages', 0, 'Automatic messages to leads: test sent');
        $bad = count(array_filter($lines, static fn($l) => str_contains($l, 'failed')));
        setFlash($bad ? 'warning' : 'success', 'Test: ' . implode('; ', $lines) . '.');
        redirect($self);
    }

    if ($act === 'resume') {
        $id = (int)($_POST['lead'] ?? 0);
        if ($id > 0) {
            amOptOut($db, $id, false, (string)($me['name'] ?? 'a manager'));
            logActivity('update', 'crm_leads', $id, 'Automatic messages started again');
            setFlash('success', 'Automatic messages to that lead are on again.');
        }
        redirect($self);
    }
    redirect($self);
}

/* ── What is shown ────────────────────────────────────────────────────────── */
$S       = amSettings();
$ch      = amChannels($S);
$clock   = amClock($db);
$stats   = amStats($db, $S);
$due     = array_slice(amDue($db, $S, 40), 0, 40);
$log     = amLog($db, 80);
$public  = amPublicUrl();
$lastRun = amGet($db, 'crm_auto_last_run');
$inHours = amInHours($S, $clock);
$green   = waProvider() === 'green';
$opted   = [];
try {
    $opted = $db->query("SELECT id, name, phone, email, stage, auto_msg_optout_at, auto_msg_optout_by FROM crm_leads
                          WHERE auto_msg_optout = 1 ORDER BY auto_msg_optout_at DESC LIMIT 40")->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) {}

$sample   = ['name' => 'Jane Wanjiru', 'agent_name' => (string)($me['name'] ?? '')];
$hh       = static fn(int $h): string => sprintf('%02d:00', $h % 24) . ($h === 24 ? ' (midnight)' : '');
$dt       = static fn(?string $v, string $f = 'j M, H:i'): string => $v ? date($f, strtotime($v)) : '—';
$stageRgb = ['hot' => '224,72,62', 'lukewarm' => '227,154,25', 'cold' => '43,143,214', 'new' => '124,77,219',
             'reserved' => '176,48,106', 'import_order' => '53,99,217', 'delivered' => '18,163,127', 'lost' => '138,125,131'];
$chip = static function (string $v): string {
    $map = ['sent' => ['ok', 'Sent'], 'failed' => ['bad', 'Failed'], 'skipped' => ['', 'Skipped'], 'sending' => ['info', 'Sending'],
            'none' => ['', '—'], 'would send' => ['info', 'Would send']];
    [$c, $l] = $map[$v] ?? ['', ucfirst($v)];
    return $l === '—' ? '<span class="text-muted">—</span>' : '<span class="am-chip ' . $c . '">' . e($l) . '</span>';
};
$dis = $canManage ? '' : ' disabled';

$crmLookOutsidePortal = true;
$pageTitle  = 'Automatic Messages';
$pageStyles = ['leads.css', 'crm_analytics.css', 'auto_messages.css'];
include __DIR__ . '/../../includes/header.php';
?>
<div class="ld ca am">

<header class="ld-head">
    <div class="ld-title">
        <span class="ld-title-ico"><i class="fa fa-robot" aria-hidden="true"></i></span>
        <div>
            <h1>Automatic messages <span class="n">from Karl</span></h1>
            <p>A welcome a day after every new lead, and a check-in every <b><?= (int)$S['days'] ?> days</b> while a lead is Hot, Lukewarm or Cold, on WhatsApp and by e-mail.</p>
        </div>
    </div>
    <div class="ld-actions">
        <span class="am-state <?= $S['enabled'] ? 'on' : 'off' ?>"><i class="dot"></i><?= $S['enabled'] ? 'On' : 'Off' ?></span>
        <?php if ($canManage): ?>
        <button type="button" class="ld-btn" data-bs-toggle="modal" data-bs-target="#amTest"><i class="fa fa-vial"></i>Send me a test</button>
        <form method="POST" onsubmit="return confirm('Send the next few messages that are due now?')">
            <input type="hidden" name="act" value="run">
            <button class="ld-btn primary"<?= $S['enabled'] ? '' : ' disabled title="Switch it on first"' ?>><i class="fa fa-paper-plane"></i>Send the next few now</button>
        </form>
        <?php endif; ?>
    </div>
</header>

<?php
$alerts = [];
if (!$S['enabled']) {
    $alerts[] = ['warn', 'fa-power-off', '<b>Switched off.</b> Nothing is sent until it is switched on under <i>Sending rules</i> below. '
        . ($canManage ? 'Send yourself a test first to see exactly what customers will get.' : 'The general manager or an administrator can switch it on.')];
}
if ($S['wa'] && !$ch['wa']) {
    $alerts[] = ['bad', 'fa-plug-circle-xmark', '<b>WhatsApp is not connected</b>, so only e-mails go out. <a href="' . BASE_URL . '/modules/whatsapp/connect.php">Connect WhatsApp</a>.'];
}
if ($S['email'] && !$ch['email']) {
    $alerts[] = ['bad', 'fa-envelope-circle-check', '<b>E-mail is not set up</b>, so only WhatsApp messages go out. Set it up under <a href="' . BASE_URL . '/modules/settings/index.php?tab=email">Settings › Email</a>.'];
}
if ($S['enabled'] && !$inHours) {
    $alerts[] = ['info', 'fa-moon', 'Outside the sending hours (' . e($hh($S['from'])) . '–' . e($hh($S['to'])) . ($S['sundays'] ? ', every day' : ', Monday to Saturday')
        . '). Messages that come due wait for the next window.'];
}
if ($S['email'] && $ch['email'] && $public === '') {
    $alerts[] = ['warn', 'fa-link-slash', '<b>The system\'s public address is not known</b>, so e-mails go without an unsubscribe link or logo (they ask the customer to reply STOP instead). '
        . 'Give the address customers can reach under <i>Sending rules</i>.'];
}
if ($ch['wa'] && $green) {
    $alerts[] = ['info', 'fa-shield-halved', 'WhatsApp goes out through the <b>WhatsApp Web bridge</b> (the QR-linked phone). Messages are spaced a few seconds apart and limited to '
        . (int)$S['cap'] . ' a day, because a burst of identical messages to people who have not saved the number is how WhatsApp bans numbers. '
        . 'At higher volumes, Meta\'s official API is the safe route.'];
}
if ($ch['wa'] && !$green) {
    $alerts[] = ['warn', 'fa-triangle-exclamation', 'WhatsApp is on <b>Meta\'s official API</b>, which delivers a message the business starts only as a template Meta has approved. '
        . 'These go as ordinary text, so WhatsApp will refuse them for anyone who has not written in the last 24 hours (e-mail is not affected). The failures are listed below.'];
}
?>
<?php if ($alerts): ?>
<div class="am-alerts">
    <?php foreach ($alerts as [$tone, $ic, $html]): ?>
    <div class="am-alert <?= $tone ?>"><i class="fa <?= $ic ?>"></i><div><?= $html ?></div></div>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<section class="ld-stats" aria-label="Summary">
    <div class="ld-stat t-emerald"><span class="ic"><i class="fa fa-paper-plane"></i></span>
        <div><b><?= (int)$stats['today'] ?> <small class="text-muted fw-semibold">/ <?= (int)$S['cap'] ?></small></b><span>sent today</span></div></div>
    <div class="ld-stat t-sapphire"><span class="ic"><i class="fa fa-calendar-week"></i></span>
        <div><b><?= (int)$stats['week'] ?></b><span><?= (int)$stats['welcomes'] ?> welcomes · <?= (int)$stats['checkins'] ?> check-ins, 7 days</span></div></div>
    <div class="ld-stat t-gold"><span class="ic"><i class="fa fa-hourglass-half"></i></span>
        <div><b><?= (int)$stats['due'] ?></b><span>due now, of <?= (int)$stats['inCadence'] ?> leads in the check-in</span></div></div>
    <div class="ld-stat t-coral"><span class="ic"><i class="fa fa-triangle-exclamation"></i></span>
        <div><b><?= (int)$stats['failed'] ?></b><span>failed in 7 days</span></div></div>
    <div class="ld-stat t-wine"><span class="ic"><i class="fa fa-hand"></i></span>
        <div><b><?= (int)$stats['optedOut'] ?></b><span>leads asked not to be messaged</span></div></div>
</section>

<form method="POST" id="amForm">
<input type="hidden" name="act" value="save">

<div class="am-msgs">
    <!-- 1. The welcome -->
    <section class="ca-panel am-msg" style="--t-rgb:18,163,127">
        <div class="ca-panel-h">
            <h2><span class="ic"><i class="fa fa-hand-holding-heart"></i></span>1 · Welcome</h2>
            <div class="form-check form-switch" title="Send the welcome">
                <input class="form-check-input" type="checkbox" role="switch" name="welcome_on" value="1" <?= $S['welcome'] ? 'checked' : '' ?><?= $dis ?> aria-label="Send the welcome">
            </div>
        </div>
        <div class="ca-panel-b">
            <p class="am-when">Once, <b>a day after a lead is entered</b>, to every new lead that is not Lost. Not to leads brought in from a spreadsheet, and not at all once more than a week late.</p>
            <div class="am-chat">
                <div class="am-chat-h"><i class="fab fa-whatsapp"></i>What the customer sees on WhatsApp</div>
                <div class="am-bubble" id="amWelcomePrev"><?= e(amWhatsAppText($S, 'welcome', $sample)) ?><time>09:00 <i class="fa fa-check-double"></i></time></div>
            </div>
            <div class="am-field">
                <label for="amWelcome">The message</label>
                <textarea class="form-control" id="amWelcome" name="welcome_text" data-prev="amWelcomePrev"<?= $dis ?>><?= e($S['welcome_text']) ?></textarea>
                <div class="hint">Use <code>{first_name}</code>, <code>{name}</code>, <code>{agent}</code> (their Customer Relations agent) or <code>{company}</code> to fill those in. Clear it to go back to the standard wording.</div>
            </div>
            <div class="am-field mb-0">
                <label for="amWelcomeSubj">E-mail subject</label>
                <input class="form-control" id="amWelcomeSubj" name="welcome_subject" value="<?= e($S['welcome_subject']) ?>" maxlength="150"<?= $dis ?>>
            </div>
        </div>
    </section>

    <!-- 2. The check-in -->
    <section class="ca-panel am-msg" style="--t-rgb:123,29,48">
        <div class="ca-panel-h">
            <h2><span class="ic"><i class="fa fa-mug-hot"></i></span>2 · Check-in</h2>
            <div class="form-check form-switch" title="Send the check-in">
                <input class="form-check-input" type="checkbox" role="switch" name="checkin_on" value="1" <?= $S['checkin'] ? 'checked' : '' ?><?= $dis ?> aria-label="Send the check-in">
            </div>
        </div>
        <div class="ca-panel-b">
            <p class="am-when">Every <b><?= (int)$S['days'] ?> days</b>, counted from when the lead was entered and then from the last check-in, for as long as the lead is
                <span class="am-stages d-inline-flex"><?php foreach (AM_STAGES as $k => $l): ?><span style="--c:<?= $stageRgb[$k] ?>"><?= e($l) ?></span><?php endforeach; ?></span></p>
            <div class="am-chat">
                <div class="am-chat-h"><i class="fab fa-whatsapp"></i>What the customer sees on WhatsApp</div>
                <div class="am-bubble" id="amCheckinPrev"><?= e(amFill($S['checkin_text'], $sample)) ?><span class="opt" id="amOptPrev"<?= $S['optout'] ? '' : ' hidden' ?>><?= e($S['optout_text']) ?></span><time>09:00 <i class="fa fa-check-double"></i></time></div>
            </div>
            <div class="am-field">
                <label for="amCheckin">The message</label>
                <textarea class="form-control" id="amCheckin" name="checkin_text" data-prev="amCheckinPrev"<?= $dis ?>><?= e($S['checkin_text']) ?></textarea>
            </div>
            <div class="row g-3">
                <div class="col-sm-8 am-field mb-0">
                    <label for="amCheckinSubj">E-mail subject</label>
                    <input class="form-control" id="amCheckinSubj" name="checkin_subject" value="<?= e($S['checkin_subject']) ?>" maxlength="150"<?= $dis ?>>
                </div>
                <div class="col-sm-4 am-field mb-0">
                    <label for="amDays">Every</label>
                    <div class="input-group">
                        <input type="number" class="form-control" id="amDays" name="checkin_days" min="7" max="90" value="<?= (int)$S['days'] ?>"<?= $dis ?>>
                        <span class="input-group-text">days</span>
                    </div>
                </div>
            </div>
        </div>
    </section>
</div>

<!-- Sending rules -->
<section class="ca-panel full" style="--t-rgb:53,99,217">
    <div class="ca-panel-h">
        <h2><span class="ic"><i class="fa fa-sliders"></i></span>Sending rules</h2>
        <span class="aside"><?= $lastRun !== '' ? 'Last pass ' . e($dt($lastRun)) : 'No pass has run yet' ?></span>
    </div>
    <div class="ca-panel-b">
        <label class="am-master" for="amOn">
            <span class="form-check form-switch"><input class="form-check-input" type="checkbox" role="switch" id="amOn" name="enabled" value="1" <?= $S['enabled'] ? 'checked' : '' ?><?= $dis ?>></span>
            <span><b>Send automatic messages to leads</b><span>Off, and nothing is sent, whatever else is set here. Turned on, the welcome starts with leads entered from a day before.</span></span>
        </label>
        <div class="am-rules">
            <div class="am-rule">
                <label>Channels</label>
                <div class="form-check"><input class="form-check-input" type="checkbox" id="amWa" name="wa" value="1" <?= $S['wa'] ? 'checked' : '' ?><?= $dis ?>>
                    <label class="form-check-label" for="amWa"><i class="fab fa-whatsapp me-1" style="color:#25d366"></i>WhatsApp</label></div>
                <div class="am-ch <?= waConfigured() ? 'ok' : 'bad' ?>"><i class="fa <?= waConfigured() ? 'fa-circle-check' : 'fa-circle-xmark' ?>"></i><?= waConfigured() ? e(waProviderLabel()) : 'Not connected' ?></div>
                <div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="amMail" name="email" value="1" <?= $S['email'] ? 'checked' : '' ?><?= $dis ?>>
                    <label class="form-check-label" for="amMail"><i class="fa fa-envelope me-1" style="color:#6366f1"></i>E-mail</label></div>
                <?php $mailOk = trim((string)getSetting('smtp_from_email', '')) !== ''; ?>
                <div class="am-ch <?= $mailOk ? 'ok' : 'bad' ?>"><i class="fa <?= $mailOk ? 'fa-circle-check' : 'fa-circle-xmark' ?>"></i><?= $mailOk ? 'From ' . e(getSetting('smtp_from_email', '')) : 'Not set up' ?></div>
            </div>
            <div class="am-rule">
                <label>Sending hours</label>
                <div class="d-flex align-items-center gap-2">
                    <select class="form-select" name="hours_from" aria-label="From"<?= $dis ?>>
                        <?php for ($i = 0; $i <= 23; $i++): ?><option value="<?= $i ?>" <?= $S['from'] === $i ? 'selected' : '' ?>><?= sprintf('%02d:00', $i) ?></option><?php endfor; ?>
                    </select>
                    <span class="text-muted">to</span>
                    <select class="form-select" name="hours_to" aria-label="To"<?= $dis ?>>
                        <?php for ($i = 1; $i <= 24; $i++): ?><option value="<?= $i ?>" <?= $S['to'] === $i ? 'selected' : '' ?>><?= sprintf('%02d:00', $i % 24) ?></option><?php endfor; ?>
                    </select>
                </div>
                <div class="form-check mt-2"><input class="form-check-input" type="checkbox" id="amSun" name="sundays" value="1" <?= $S['sundays'] ? 'checked' : '' ?><?= $dis ?>>
                    <label class="form-check-label" for="amSun">Send on Sundays too</label></div>
                <div class="hint">Nairobi time. A message that comes due outside these hours waits for the next morning.</div>
            </div>
            <div class="am-rule">
                <label for="amCap">At most per day</label>
                <div class="input-group">
                    <input type="number" class="form-control" id="amCap" name="daily_cap" min="1" max="500" value="<?= (int)$S['cap'] ?>"<?= $dis ?>>
                    <span class="input-group-text">messages</span>
                </div>
                <div class="hint">Sent a few at a time through the day. When more are due than this, the longest-waiting go first and the rest the next day.</div>
            </div>
            <div class="am-rule">
                <label>Opting out</label>
                <div class="form-check"><input class="form-check-input" type="checkbox" id="amOpt" name="optout_line" value="1" <?= $S['optout'] ? 'checked' : '' ?><?= $dis ?>>
                    <label class="form-check-label" for="amOpt">Add this line to the WhatsApp check-in</label></div>
                <input class="form-control form-control-sm mt-1" id="amOptText" name="optout_text" value="<?= e($S['optout_text']) ?>" maxlength="200"<?= $dis ?>>
                <div class="hint">A customer who replies STOP, or follows the link at the foot of every e-mail, is not messaged again.</div>
            </div>
            <div class="am-rule wide">
                <label for="amUrl">The system's public address</label>
                <input class="form-control" id="amUrl" name="public_url" value="<?= e((string)getSetting('crm_auto_public_url', '')) ?>"
                       placeholder="<?= e($public !== '' ? $public : 'https://system.mascardi.co.ke') ?>"<?= $dis ?>>
                <div class="hint">Where a customer's unsubscribe link and the logo in e-mails point. Filled in by itself the first time the system is used at a public address; never <code>localhost</code>.</div>
            </div>
        </div>
        <?php if ($canManage): ?>
        <div class="am-save">
            <span>Changes apply from the next pass, a few minutes away.</span>
            <button type="submit" class="ld-btn primary"><i class="fa fa-check"></i>Save</button>
        </div>
        <?php endif; ?>
    </div>
</section>
</form>

<div class="ca-row b">
    <!-- Who is due -->
    <section class="ca-panel" style="--t-rgb:200,150,62">
        <div class="ca-panel-h">
            <h2><span class="ic"><i class="fa fa-hourglass-half"></i></span>Due now</h2>
            <span class="aside"><?= (int)$stats['due'] ?> waiting<?= $stats['due'] > count($due) ? ', the first ' . count($due) . ' shown' : '' ?></span>
        </div>
        <div class="ca-panel-b">
            <?php if (!$due): ?><div class="ca-none"><i class="fa fa-circle-check me-1"></i>Nobody is due.</div><?php else: ?>
            <div class="am-scroll">
            <table class="am-table">
                <thead><tr><th>Lead</th><th>Message</th><th>Due since</th><th>Reach</th></tr></thead>
                <tbody>
                <?php foreach ($due as $l): ?>
                    <tr>
                        <td><a href="view_lead.php?id=<?= (int)$l['id'] ?>"><?= e($l['name']) ?></a>
                            <small><span class="am-stages d-inline-flex"><span style="--c:<?= $stageRgb[$l['stage']] ?? '138,125,131' ?>"><?= e(ucwords(str_replace('_', ' ', (string)$l['stage']))) ?></span></span>
                                <?= $l['agent_name'] ? ' ' . e($l['agent_name']) : '' ?></small></td>
                        <td><?= $l['kind'] === 'welcome' ? 'Welcome' : 'Check-in ' . (int)$l['seq'] ?></td>
                        <td><?= e($dt($l['due_at'])) ?></td>
                        <td><span class="am-reach"><i class="fab fa-whatsapp <?= trim((string)$l['phone']) !== '' ? 'on' : '' ?>" title="<?= trim((string)$l['phone']) !== '' ? 'Phone on file' : 'No phone' ?>"></i>
                            <i class="fa fa-envelope <?= filter_var(trim((string)$l['email']), FILTER_VALIDATE_EMAIL) ? 'on' : '' ?>" title="<?= trim((string)$l['email']) !== '' ? 'E-mail on file' : 'No e-mail' ?>"></i></span></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- Who asked us to stop -->
    <section class="ca-panel" style="--t-rgb:138,125,131">
        <div class="ca-panel-h">
            <h2><span class="ic"><i class="fa fa-hand"></i></span>Asked not to be messaged</h2>
            <span class="aside"><?= (int)$stats['optedOut'] ?></span>
        </div>
        <div class="ca-panel-b">
            <?php if (!$opted): ?><div class="ca-none">Nobody has opted out.</div><?php else: ?>
            <div class="am-scroll">
            <table class="am-table">
                <thead><tr><th>Lead</th><th>Since</th><th>How</th><?php if ($canManage): ?><th></th><?php endif; ?></tr></thead>
                <tbody>
                <?php foreach ($opted as $o):
                    $by = (string)$o['auto_msg_optout_by'];
                    $how = $by === 'whatsapp' ? 'Replied STOP' : ($by === 'email' ? 'Unsubscribed by e-mail' : 'Stopped by ' . $by); ?>
                    <tr>
                        <td><a href="view_lead.php?id=<?= (int)$o['id'] ?>"><?= e($o['name']) ?></a><small><?= e($o['phone'] ?: $o['email']) ?></small></td>
                        <td><?= e($dt($o['auto_msg_optout_at'], 'j M Y')) ?></td>
                        <td><?= e($how) ?></td>
                        <?php if ($canManage): ?>
                        <td class="text-end">
                            <form method="POST" onsubmit="return confirm('Start sending automatic messages to <?= e(addslashes((string)$o['name'])) ?> again? Only do this if they have asked for it.')">
                                <input type="hidden" name="act" value="resume"><input type="hidden" name="lead" value="<?= (int)$o['id'] ?>">
                                <button class="btn btn-sm btn-light">Start again</button>
                            </form>
                        </td>
                        <?php endif; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            </div>
            <?php endif; ?>
        </div>
    </section>
</div>

<!-- What went out -->
<section class="ca-panel full" style="--t-rgb:18,163,127">
    <div class="ca-panel-h">
        <h2><span class="ic"><i class="fa fa-list-check"></i></span>Sent lately</h2>
        <span class="aside">the latest <?= count($log) ?></span>
    </div>
    <div class="ca-panel-b">
        <?php if (!$log): ?><div class="ca-none">Nothing has been sent yet.</div><?php else: ?>
        <div class="table-responsive am-scroll" style="max-height:620px">
        <table class="am-table">
            <thead><tr><th>When</th><th>Lead</th><th>Message</th><th>WhatsApp</th><th>E-mail</th><th>Result</th><th>What was said</th></tr></thead>
            <tbody>
            <?php foreach ($log as $m): ?>
                <tr>
                    <td><?= e($dt($m['done_at'] ?: $m['updated_at'])) ?><?php if ((int)$m['attempts'] > 1): ?><small><?= (int)$m['attempts'] ?> tries</small><?php endif; ?></td>
                    <td><?php if ($m['lead_name'] !== null): ?><a href="view_lead.php?id=<?= (int)$m['lead_id'] ?>"><?= e($m['lead_name']) ?></a><?php else: ?><span class="text-muted">Lead deleted</span><?php endif; ?></td>
                    <td><?= $m['kind'] === 'welcome' ? 'Welcome' : 'Check-in ' . (int)$m['seq'] ?></td>
                    <td><?= $chip((string)$m['whatsapp']) ?></td>
                    <td><?= $chip((string)$m['email']) ?></td>
                    <td><?= $chip((string)$m['status']) ?></td>
                    <td><?= $m['error'] ? '<span class="am-err">' . e($m['error']) . '</span>' : '' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>
</section>

</div>

<?php
$extraJs = '<script>
(function () {
    // The WhatsApp previews follow what is typed.
    var sample = ' . json_encode(['{first_name}' => 'Jane', '{name}' => 'Jane Wanjiru', '{agent}' => (string)($sample['agent_name'] ?: 'the Mascardi team'),
                                  '{company}' => (string)getSetting('company_name', 'Mascardi')]) . ';
    function fill(t) { Object.keys(sample).forEach(function (k) { t = t.split(k).join(sample[k]); }); return t; }
    document.querySelectorAll("textarea[data-prev]").forEach(function (ta) {
        var prev = document.getElementById(ta.getAttribute("data-prev"));
        if (!prev) return;
        ta.addEventListener("input", function () {
            var node = prev.firstChild;
            if (node && node.nodeType === 3) node.nodeValue = fill(ta.value);
            else prev.insertBefore(document.createTextNode(fill(ta.value)), prev.firstChild);
        });
    });
    var opt = document.getElementById("amOpt"), optText = document.getElementById("amOptText"), optPrev = document.getElementById("amOptPrev");
    if (opt && optPrev) {
        opt.addEventListener("change", function () { optPrev.hidden = !opt.checked; });
        if (optText) optText.addEventListener("input", function () { optPrev.textContent = optText.value; });
    }
}());
</script>';

if ($canManage): ob_start(); ?>
<div class="modal fade ld-modal ld" id="amTest" tabindex="-1" aria-labelledby="amTestTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" class="modal-content">
            <input type="hidden" name="act" value="test">
            <div class="modal-header">
                <span class="ld-modal-ico"><i class="fa fa-vial"></i></span>
                <h5 class="modal-title" id="amTestTitle">Send me a test<small>Both messages, exactly as a customer gets them</small></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted">The welcome and the check-in go to the number and address below, with the wording as last saved. No lead is touched and nothing is counted.</p>
                <div class="mb-3">
                    <label class="form-label fw-semibold" for="amTestPhone">WhatsApp number</label>
                    <input class="form-control" id="amTestPhone" name="test_phone" placeholder="07XX XXX XXX">
                </div>
                <div class="mb-3">
                    <label class="form-label fw-semibold" for="amTestEmail">E-mail address</label>
                    <input class="form-control" id="amTestEmail" name="test_email" type="email" placeholder="you@example.com">
                </div>
                <div>
                    <label class="form-label fw-semibold" for="amTestName">Name to use for {first_name}</label>
                    <input class="form-control" id="amTestName" name="test_name" value="<?= e((string)($me['name'] ?? '')) ?>">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary"><i class="fa fa-paper-plane me-1"></i>Send the test</button>
            </div>
        </form>
    </div>
</div>
<?php $extraModal = ob_get_clean(); endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
