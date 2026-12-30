<?php
/**
 * A client's account: everything they are to the company, on one page.
 *
 *   The hero      who they are, how to reach them, and the money at a glance:
 *                 what they have spent with us, what they owe, the business
 *                 done, their last payment.
 *   Overview      balances account by account (service, cars, charges,
 *                 finance), twelve months of payments, a statement for any
 *                 period, their details and what happened lately.
 *   Cars          every car that is theirs: owned, bought, reserved, on order,
 *                 being sold with us.
 *   Bookings, Quotations, Invoices, Receipts (every payment, from every book),
 *   Purchases & finance, Documents.
 *   Messages      write to the client on the portal, e-mail, SMS and WhatsApp
 *                 at once, from templates, and see everything they have been
 *                 sent, by staff and by the system, and whether it went.
 *   Portal        their access to the client portal.
 *
 * The figures come from caAccount() (_account.php), which the statement uses
 * too, so the two always agree.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/workflow.php';
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_account.php';
require_once __DIR__ . '/../../includes/mailer.php';
require_once __DIR__ . '/../../includes/client_notify.php';
require_once __DIR__ . '/../crm/_documents.php';
requireLogin();
canAccess('clients') || die('Access denied.');
$db   = getDB();
$user = authUser();
$id   = (int)($_GET['id'] ?? 0);
if (!$id) redirect(BASE_URL . '/modules/clients/index.php');

try { $db->exec("ALTER TABLE clients ADD COLUMN kra_pin VARCHAR(20) NULL AFTER id_number"); } catch (\Throwable $_) {}
try { $db->exec("ALTER TABLE car_sales ADD COLUMN client_id INT NULL DEFAULT NULL"); } catch (\Throwable $_) {}
$client = $db->prepare("SELECT * FROM clients WHERE id=?");
$client->execute([$id]); $client = $client->fetch(PDO::FETCH_ASSOC);
if (!$client) { setFlash('error','Not found.'); redirect(BASE_URL.'/modules/clients/index.php'); }
$self = BASE_URL . '/modules/clients/view.php?id=' . $id;

// ── Link a sale to this client ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['link_sale_id']) && canWrite('clients')) {
    $linkSaleId = (int)$_POST['link_sale_id'];
    if ($linkSaleId) {
        $db->prepare("UPDATE car_sales SET client_id = ? WHERE id = ? AND (client_id IS NULL OR client_id = ?)")
           ->execute([$id, $linkSaleId, $id]);
        logActivity('update', 'clients', $id, 'Linked sale #' . $linkSaleId . ' to the client');
        setFlash('success', 'Sale linked to this client.');
    }
    redirect($self . '#purchases');
}

// ── Portal access ────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['portal_action']) && canWrite('clients')) {
    $portalAction = $_POST['portal_action'];
    if ($portalAction === 'enable') {
        $db->prepare("UPDATE clients SET portal_enabled=1 WHERE id=?")->execute([$id]);
        logActivity('update', 'clients', $id, 'Client portal enabled');
        setFlash('success', 'Client portal enabled. Set a password so the client can log in.');
    } elseif ($portalAction === 'disable') {
        $db->prepare("UPDATE clients SET portal_enabled=0 WHERE id=?")->execute([$id]);
        logActivity('update', 'clients', $id, 'Client portal disabled');
        setFlash('success', 'Client portal disabled.');
    } elseif ($portalAction === 'set_password') {
        $pw = trim($_POST['portal_password'] ?? '');
        if (strlen($pw) < 6) {
            setFlash('error', 'Password must be at least 6 characters.');
        } else {
            $hash = password_hash($pw, PASSWORD_DEFAULT);
            $db->prepare("UPDATE clients SET portal_password=?, portal_enabled=1 WHERE id=?")->execute([$hash, $id]);
            logActivity('update', 'clients', $id, 'Client portal password set');
            setFlash('success', 'Portal password set. The client can now log in with their email and the new password.');
        }
    }
    redirect($self . '#portal');
}

// ── A message to the client, on the channels picked ──────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['send_notice'])) {
    $subject  = trim((string)($_POST['notice_subject'] ?? ''));
    $message  = trim((string)($_POST['notice_message'] ?? ''));
    $channels = array_values(array_intersect((array)($_POST['channels'] ?? []), ['portal', 'email', 'sms', 'whatsapp']));
    if ($subject === '' || $message === '') {
        setFlash('error', 'Write a subject and a message first.');
    } elseif (!$channels) {
        setFlash('error', 'Pick at least one way to send it.');
    } elseif (mb_strlen($subject) > 200 || mb_strlen($message) > 5000) {
        setFlash('error', 'That message is too long (subject up to 200 characters, message up to 5,000).');
    } else {
        $res = [];
        // The e-mail can carry a button to their portal; the other channels
        // get the message as written.
        $withLink = !empty($_POST['portal_button']) && in_array('email', $channels, true);
        $rest = $withLink ? array_values(array_diff($channels, ['email'])) : $channels;
        if ($rest) $res += cnSend($db, $client, $subject, $message, $rest, ['event' => 'manual']);
        if ($withLink) {
            $res += cnSend($db, $client, $subject, $message, ['email'],
                           ['event' => 'manual', 'link_url' => BASE_URL . '/client/login.php', 'link_label' => 'Open my client portal']);
        }
        $meta = cnChannelMeta();
        $ok = []; $bad = [];
        foreach ($res as $ch => $r) {
            if ($r['ok']) $ok[] = $meta[$ch][0];
            else $bad[] = $meta[$ch][0] . ($r['error'] !== '' ? ' (' . $r['error'] . ')' : '');
        }
        logActivity('notify', 'clients', $id, 'Message to client "' . mb_substr($subject, 0, 80) . '": sent by ' . ($ok ? implode(', ', $ok) : 'nothing')
                    . ($bad ? '; not sent by ' . implode(', ', $bad) : ''));
        if ($ok && !$bad)      setFlash('success', 'Message sent by ' . implode(', ', $ok) . '.');
        elseif ($ok)           setFlash('warning', 'Sent by ' . implode(', ', $ok) . '. Not sent by ' . implode('; ', $bad) . '.');
        else                   setFlash('error', 'The message did not go: ' . implode('; ', $bad) . '.');
    }
    redirect($self . '#messages');
}

// ── Everything on the account ────────────────────────────────────────────
$A        = caAccount($db, $client);
$T        = $A['totals'];
$cars     = $A['cars'];
$bookings = $A['bookings'];
$quotes   = $A['quotes'];
$invoices = $A['invoices'];
$receipts = $A['receipts'];
$today    = $A['today'];
[$tierLabel, $tierKey, $tierIcon] = caTier((float)$T['business']);
$buyCount = count($A['purchases']) + count($A['legacy_sales']);
$history  = cnHistory($db, $id, 200);
try {
    $nq = $db->prepare("SELECT * FROM client_notices WHERE client_id = ?
                           AND id NOT IN (SELECT notice_id FROM client_notification_log WHERE client_id = ? AND notice_id IS NOT NULL)
                      ORDER BY created_at DESC LIMIT 60");
    $nq->execute([$id, $id]); $oldNotices = $nq->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $_) { $oldNotices = []; }
$unread    = (int)cpVal($db, "SELECT COUNT(*) FROM client_notices WHERE client_id = ? AND is_read = 0", [$id], 0);
$signedDocs = clientDocsFor($db, $id);
$docTypes   = leadDocTypes();
$carDocs    = [];
if ($cars && canAccess('car_documents')) {
    $cids = array_map(static fn($c) => (int)$c['id'], $cars);
    $carDocs = cpRows($db, "SELECT d.*, c.make, c.model, c.year, c.registration_number FROM car_documents d JOIN cars c ON c.id = d.car_id
                             WHERE d.car_id IN (" . cpIn($cids) . ") ORDER BY d.created_at DESC", $cids);
}
$chan     = cnChannels($client);
$chanMeta = cnChannelMeta();
$manager  = null;
foreach ($A['leads'] as $l) if (!empty($l['manager_name'])) { $manager = $l['manager_name']; break; }

// Messages, grouped: one send on three channels is one message, three ticks.
$msgs = [];
foreach ($history as $h) {
    $gk = md5($h['subject'] . '|' . $h['message'] . '|' . substr((string)$h['created_at'], 0, 16) . '|' . $h['event'] . '|' . $h['sent_by']);
    if (!isset($msgs[$gk])) $msgs[$gk] = ['at' => $h['created_at'], 'subject' => $h['subject'], 'message' => $h['message'], 'event' => $h['event'],
                                        'sender' => $h['sender'], 'by' => $h['sent_by'], 'ch' => []];
    $msgs[$gk]['ch'][] = $h;
}
foreach ($oldNotices as $n) {
    $msgs['n' . $n['id']] = ['at' => $n['created_at'], 'subject' => $n['subject'], 'message' => $n['message'], 'event' => 'manual', 'sender' => $n['sent_by'],
                             'by' => 1, 'ch' => [['channel' => 'portal', 'status' => 'sent', 'error' => '', 'is_read' => $n['is_read'], 'recipient' => 'Portal inbox']]];
}
uasort($msgs, static fn($a, $b) => strcmp((string)$b['at'], (string)$a['at']));
$eventLabel = ['manual' => 'Message from the team', 'reservation' => 'Car reserved', 'deposit' => 'Payment received', 'quotation' => 'Quotation',
               'invoice' => 'Invoice', 'booking' => 'Service booking', 'delivery' => 'Car delivered', 'statement' => 'Statement',
               'reminder' => 'Balance reminder', 'invoice_due' => 'Invoice due reminder', 'service_due' => 'Service due reminder',
               'monthly_statement' => 'Monthly statement', 'payment' => 'Payment received',
               'instalment' => 'Instalment reminder', 'finance_plan' => 'Finance plan'];

// Recent activity, newest first.
$tl = [];
foreach (array_slice($receipts, 0, 6) as $r) if ($r['status'] === 'confirmed')
    $tl[] = ['at' => $r['date'], 'title' => 'Paid ' . money($r['amount']), 'sub' => $r['kind'] . ($r['for'] !== '' ? ' · ' . $r['for'] : ''), 'tone' => 'emerald', 'icon' => 'fa-circle-check', 'href' => $r['href']];
foreach (array_slice($invoices, 0, 5) as $i) {
    [$lbl, $tone] = cpStatus((string)$i['status']);
    $tl[] = ['at' => (string)($i['date'] ?: $i['created_at']), 'title' => 'Invoice ' . $i['invoice_number'], 'sub' => money((float)$i['total']) . ' · ' . $lbl, 'tone' => $tone, 'icon' => 'fa-file-invoice-dollar',
             'href' => BASE_URL . '/modules/invoices/view.php?id=' . (int)$i['id']];
}
foreach (array_slice($bookings, 0, 5) as $b) {
    [, $lbl, $tone] = cpBookingStage($b);
    $tl[] = ['at' => (string)$b['created_at'], 'title' => 'Booking ' . $b['booking_number'], 'sub' => $lbl . (cpCarName($b) !== '' ? ' · ' . cpCarName($b) : ''), 'tone' => $tone, 'icon' => 'fa-calendar-check',
             'href' => BASE_URL . '/modules/service_bookings/view.php?id=' . (int)$b['id']];
}
foreach (array_slice($quotes, 0, 3) as $q) {
    $tl[] = ['at' => (string)($q['date'] ?: $q['created_at']), 'title' => 'Quotation ' . $q['quotation_number'], 'sub' => money((float)$q['total']), 'tone' => 'sky', 'icon' => 'fa-file-lines',
             'href' => BASE_URL . '/modules/quotations/view.php?id=' . (int)$q['id']];
}
foreach (array_slice($msgs, 0, 4) as $m) {
    $tl[] = ['at' => (string)$m['at'], 'title' => (string)$m['subject'], 'sub' => $eventLabel[$m['event']] ?? 'Message', 'tone' => 'indigo', 'icon' => 'fa-paper-plane', 'href' => '#messages'];
}
usort($tl, static fn($a, $b) => strcmp($b['at'], $a['at']));
$tl = array_slice($tl, 0, 8);

$lastPay = null;
foreach ($receipts as $r) if ($r['status'] === 'confirmed') { $lastPay = $r; break; }
$lastVisit = null;
foreach ($bookings as $b) { $d = $b['preferred_date'] ?: $b['booking_date'] ?: substr((string)$b['created_at'], 0, 10); if ($d <= $today && (!$lastVisit || $d > $lastVisit)) $lastVisit = $d; }

// Statement periods, on the database's calendar.
$t0 = strtotime($today);
$presets = [
    'This month'     => [date('Y-m-01', $t0), $today],
    'Last month'     => [date('Y-m-01', strtotime('first day of last month', $t0)), date('Y-m-t', strtotime('first day of last month', $t0))],
    'This year'      => [date('Y-01-01', $t0), $today],
    'Last 12 months' => [date('Y-m-d', strtotime('-12 months +1 day', $t0)), $today],
    'All time'       => ['', ''],
];
$stmtUrl = static fn(string $f, string $t) => 'statement.php?id=' . $id . ($f !== '' ? '&from=' . $f : '') . ($t !== '' ? '&to=' . $t : '');

// Message templates, filled in for this client.
$company  = (string)getSetting('company_name', 'Mascardi');
$first    = cpFirstName((string)$client['name']);
$carName  = $cars ? (cpCarName($cars[0]) ?: 'vehicle') : 'vehicle';
$portal   = BASE_URL . '/client/login.php';
$sign     = "Kind regards,\n" . ($user['name'] ?? '') . "\n" . $company;
$templates = [];
if ($T['owed'] > 0.5) {
    $templates['reminder'] = ['Balance reminder', 'fa-bell', 'A reminder about your account balance',
        "Dear {$first},\n\nThis is a friendly reminder that your account with {$company} has a balance of " . money($T['owed']) . ".\n\nYou can see the details and every receipt in your client portal: {$portal}\n\nIf you have already paid, thank you, and please ignore this message. If anything is unclear, just reply and we will help.\n\n{$sign}"];
}
$templates['thanks'] = ['Thank you', 'fa-heart', 'Thank you for your payment',
    "Dear {$first},\n\nThank you for your payment. It has been received and recorded on your account" . ($T['owed'] > 0.5 ? ", which now stands at " . money($T['owed']) : ', which is fully settled') . ".\n\nYour receipts are always available in your client portal: {$portal}\n\n{$sign}"];
$templates['ready'] = ['Vehicle ready', 'fa-car-side', 'Your vehicle is ready for collection',
    "Dear {$first},\n\nGood news: your {$carName} is ready for collection. Please let us know when you will come by, and we will have everything prepared for you.\n\n{$sign}"];
$templates['booking'] = ['Booking confirmed', 'fa-calendar-check', 'Your service booking is confirmed',
    "Dear {$first},\n\nYour service booking with {$company} is confirmed. We look forward to seeing you. If you need to change the date or time, just reply to this message.\n\n{$sign}"];
$templates['statement'] = ['Statement', 'fa-file-lines', 'Your account statement',
    "Dear {$first},\n\nYour up-to-date account statement is available in your client portal: {$portal}\n\nThere you can see your invoices, payments and balance at any time.\n\n{$sign}"];
$templates['docs'] = ['Documents ready', 'fa-folder-open', 'Your documents are ready',
    "Dear {$first},\n\nYour documents are ready. You can collect them from us, and copies are in your client portal: {$portal}\n\n{$sign}"];
$templates['welcome'] = ['Portal welcome', 'fa-door-open', 'Welcome to your client portal',
    "Dear {$first},\n\nYou now have your own client portal with {$company}. Sign in at {$portal} with your e-mail address to see your cars, bookings, invoices, payments and documents, and to book a service.\n\n{$sign}"];

$k   = static fn($v) => number_format((float)$v);
$canEditClient = canWrite('clients');
$portalLive    = !empty($client['portal_enabled']) && !empty($client['portal_password']);
$waDigits = preg_replace('/\D+/', '', (string)$client['phone']);
if (str_starts_with($waDigits, '0')) $waDigits = '254' . substr($waDigits, 1);

$pageTitle  = $client['name'];
$pageStyles = ['client_account.css'];
$chartData  = ['labels' => array_column($A['months'], 'label'), 'paid' => array_map(static fn($m) => round($m['paid']), $A['months'])];
$extraJs = '<script src="' . BASE_URL . '/assets/vendor/chartjs/chart.umd.min.js?v=4.4.0"></script>'
         . '<script>window.ACX = ' . json_encode(['chart' => $chartData, 'templates' => array_map(static fn($t) => ['s' => $t[2], 'm' => $t[3]], $templates)], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) . ';</script>'
         . '<script src="' . BASE_URL . '/assets/js/client_account.js?v=' . (int)@filemtime(BASE_PATH . '/assets/js/client_account.js') . '"></script>';
include __DIR__ . '/../../includes/header.php';

/** A tone chip. */
$chip = static fn(string $label, string $tone, string $icon = '') => '<span class="acx-chip t-' . e($tone) . '">' . ($icon ? '<i class="fa ' . e($icon) . '"></i>' : '<i class="d"></i>') . e($label) . '</span>';
$st   = static function (string $status) use ($chip): string { [$l, $t] = cpStatus($status); return $chip($l, $t); };
$empty = static function (string $icon, string $title, string $text, string $action = ''): void { ?>
    <div class="acx-empty"><div class="ic"><i class="fa <?= e($icon) ?>"></i></div><b><?= e($title) ?></b><p><?= e($text) ?></p><?= $action ?></div>
<?php };
?>
<?php /* Step 1 of the workshop's nine. From here the rail's forward button is
         the service booking, which is how a client becomes a job. */
wfRail(wfStepOf('clients'), wfContext(['client_id' => $id])); ?>

<div class="acx">

<!-- ═══ The hero ═══════════════════════════════════════════════════════════ -->
<section class="acx-hero">
    <div class="acx-hero-top">
        <div class="acx-who">
            <div class="acx-avatar tier-<?= e($tierKey) ?>"><?= e(cpInitials((string)$client['name'])) ?></div>
            <div class="acx-name">
                <h1><?= e($client['name']) ?></h1>
                <div class="acx-tags">
                    <span class="acx-tag tier-<?= e($tierKey) ?>"><i class="fa <?= e($tierIcon) ?>"></i><?= e($tierLabel) ?></span>
                    <?php if ($buyCount > 1): ?><span class="acx-tag"><i class="fa fa-rotate"></i>Repeat buyer</span><?php endif; ?>
                    <?php if (($client['status'] ?? 'active') !== 'active'): ?><span class="acx-tag off"><i class="fa fa-circle-pause"></i><?= e(ucfirst((string)$client['status'])) ?></span><?php endif; ?>
                    <?php if ($portalLive): ?><span class="acx-tag ok"><i class="fa fa-circle-check"></i>Portal active</span>
                    <?php elseif (!empty($client['portal_enabled'])): ?><span class="acx-tag warn"><i class="fa fa-key"></i>Portal: no password</span>
                    <?php else: ?><span class="acx-tag off"><i class="fa fa-globe"></i>No portal</span><?php endif; ?>
                    <span class="acx-tag"><i class="fa fa-clock"></i>Client since <?= e(cpDate((string)$client['created_at'], 'M Y')) ?></span>
                </div>
                <div class="acx-contacts">
                    <?php if (!empty($client['phone'])): ?>
                    <a class="acx-contact ph" href="tel:<?= e(preg_replace('/[^\d+]/', '', (string)$client['phone'])) ?>"><span class="ic"><i class="fa fa-phone"></i></span><?= e($client['phone']) ?></a>
                    <?php if (strlen($waDigits) >= 9): ?>
                    <a class="acx-contact wa" href="<?= canAccess('whatsapp') ? BASE_URL . '/modules/whatsapp/index.php?phone=' . urlencode($waDigits) : 'https://wa.me/' . e($waDigits) ?>" target="_blank" rel="noopener"><span class="ic"><i class="fab fa-whatsapp"></i></span>WhatsApp</a>
                    <?php endif; ?>
                    <?php if (canAccess('callcenter')): ?>
                    <a class="acx-contact ph" href="<?= BASE_URL ?>/modules/callcenter/dialer.php?to=<?= urlencode((string)$client['phone']) ?>&name=<?= urlencode((string)$client['name']) ?>"><span class="ic"><i class="fa fa-headset"></i></span>Call from the system</a>
                    <?php endif; ?>
                    <?php endif; ?>
                    <?php if (!empty($client['email'])): ?>
                    <a class="acx-contact em" href="mailto:<?= e($client['email']) ?>"><span class="ic"><i class="fa fa-envelope"></i></span><?= e($client['email']) ?></a>
                    <?php endif; ?>
                    <?php if (!empty($client['id_number'])): ?><span class="acx-contact id"><span class="ic"><i class="fa fa-id-card"></i></span>ID <?= e($client['id_number']) ?></span><?php endif; ?>
                    <?php if (!empty($client['kra_pin'])): ?><span class="acx-contact id"><span class="ic"><i class="fa fa-landmark"></i></span>KRA <?= e($client['kra_pin']) ?></span><?php endif; ?>
                </div>
            </div>
        </div>
        <div class="acx-acts">
            <a href="<?= e($stmtUrl('', '')) ?>" target="_blank" class="acx-btn gold"><i class="fa fa-file-invoice"></i>Statement</a>
            <button type="button" class="acx-btn" data-acx-go="messages"><i class="fa fa-paper-plane"></i>Message</button>
            <?php if (canEditDelete() && canWrite('service_bookings')): ?>
            <a href="<?= BASE_URL ?>/modules/service_bookings/add.php?client_id=<?= $id ?>" class="acx-btn"><i class="fa fa-calendar-plus"></i>Book service</a>
            <?php endif; ?>
            <?php if (canEditDelete()): ?>
            <a href="edit.php?id=<?= $id ?>" class="acx-btn icon" title="Edit client"><i class="fa fa-pen"></i></a>
            <?php endif; ?>
            <a href="index.php" class="acx-btn icon" title="All clients"><i class="fa fa-arrow-left"></i></a>
            <?php if (canDelete('clients')): ?>
            <a href="delete.php?id=<?= $id ?>" class="acx-btn icon danger" title="Delete client"
               onclick="return confirm('Permanently delete client &quot;<?= e($client['name']) ?>&quot;? This cannot be undone.')"><i class="fa fa-trash"></i></a>
            <?php endif; ?>
        </div>
    </div>
    <div class="acx-figs">
        <div class="acx-fig spent">
            <small><i class="fa fa-sack-dollar"></i>Spent with us</small>
            <b><span class="cur">KES</span><?= $k($T['spent']) ?></b>
            <span><?= count(array_filter($receipts, static fn($r) => $r['status'] === 'confirmed')) ?> payments, all time</span>
        </div>
        <div class="acx-fig owed <?= $T['owed'] > 0.5 ? 'has' : 'clear' ?>">
            <small><i class="fa fa-scale-balanced"></i><?= $T['owed'] < -0.5 ? 'In credit' : 'Balance owed' ?></small>
            <b><span class="cur">KES</span><?= $k(abs($T['owed'])) ?></b>
            <?php $nAcc = count(array_filter([$T['service_balance'] > 0.5, $T['vehicle_balance'] > 0.5, $T['charges_balance'] > 0.5, $T['finance_balance'] > 0.5])); ?>
            <span><?php if ($T['owed'] <= 0.5): ?><?= $T['owed'] < -0.5 ? 'Paid ahead on service' : 'Nothing owed: all settled' ?>
                  <?php else: ?><?= $T['finance_overdue'] > 0.5 ? '<strong class="od">KES ' . $k($T['finance_overdue']) . ' overdue</strong>' : 'On ' . $nAcc . ' account' . ($nAcc === 1 ? '' : 's') ?><?= $T['finance_future'] > 0.5 ? ' · KES ' . $k($T['finance_future']) . ' not yet due' : '' ?><?php endif; ?></span>
        </div>
        <div class="acx-fig">
            <small><i class="fa fa-chart-line"></i>Business with us</small>
            <b><span class="cur">KES</span><?= $k($T['business']) ?></b>
            <span><?= $buyCount ?> car<?= $buyCount === 1 ? '' : 's' ?> bought · <?= count($invoices) ?> invoice<?= count($invoices) === 1 ? '' : 's' ?></span>
        </div>
        <div class="acx-fig">
            <small><i class="fa fa-receipt"></i>Last payment</small>
            <?php if ($lastPay): ?>
            <b><span class="cur">KES</span><?= $k($lastPay['amount']) ?></b>
            <span><?= e(cpDate($lastPay['date'])) ?> · <?= e($lastPay['kind']) ?></span>
            <?php else: ?>
            <b>—</b><span><?= $lastVisit ? 'Last visit ' . e(cpDate($lastVisit)) : 'No payments yet' ?></span>
            <?php endif; ?>
        </div>
    </div>
</section>

<!-- ═══ Tabs ═══════════════════════════════════════════════════════════════ -->
<?php
$buyN = $buyCount + count($A['credit']) + count($A['consignments']);
$docN = count($signedDocs) + count($carDocs);
$unpaidN = count(array_filter($invoices, static fn($i) => in_array($i['status'], ['unpaid', 'partial'], true)));
$tabs = [
    'overview'  => ['Overview', 'fa-gauge-high', null],
    'cars'      => ['Cars', 'fa-car', count($cars)],
    'bookings'  => ['Bookings', 'fa-calendar-check', count($bookings)],
    'quotes'    => ['Quotations', 'fa-file-lines', count($quotes)],
    'invoices'  => ['Invoices', 'fa-file-invoice-dollar', count($invoices)],
    'receipts'  => ['Receipts', 'fa-receipt', count($receipts)],
    'purchases' => ['Purchases', 'fa-key', $buyN],
    'documents' => ['Documents', 'fa-folder-open', $docN],
    'messages'  => ['Messages', 'fa-paper-plane', count($msgs)],
    'portal'    => ['Portal', 'fa-globe', null],
];
?>
<nav class="acx-tabs" role="tablist">
    <?php foreach ($tabs as $key => [$label, $icon, $n]): ?>
    <button type="button" class="<?= $key === 'overview' ? 'active' : '' ?>" data-bs-toggle="tab" data-bs-target="#acx-<?= $key ?>" role="tab" data-acx-tab="<?= $key ?>">
        <i class="fa <?= $icon ?>"></i><?= e($label) ?>
        <?php if ($n): ?><span class="n<?= $key === 'invoices' && $unpaidN ? ' hot' : '' ?>"<?= $key === 'invoices' && $unpaidN ? ' title="' . $unpaidN . ' unpaid"' : '' ?>><?= $key === 'invoices' && $unpaidN ? $unpaidN : $n ?></span><?php endif; ?>
    </button>
    <?php endforeach; ?>
</nav>

<div class="tab-content">

<!-- ═══ Overview ═══════════════════════════════════════════════════════════ -->
<div class="tab-pane fade show active" id="acx-overview" role="tabpanel">
<div class="acx-grid">
    <div>
        <div class="acx-panel">
            <div class="acx-ph">
                <div><h3><span class="ic"><i class="fa fa-scale-balanced"></i></span>Balances by account</h3><p>What was charged, what has been paid and what is left, on each account.</p></div>
                <div class="r"><a href="<?= e($stmtUrl('', '')) ?>" target="_blank" class="acx-sbtn"><i class="fa fa-file-invoice"></i>Full statement</a></div>
            </div>
            <?php
            $acc = [];
            if ($T['service_billed'] > 0 || $T['service_paid'] > 0)
                $acc[] = ['Service & workshop', count($invoices) . ' invoice' . (count($invoices) === 1 ? '' : 's'), 'sky', 'fa-screwdriver-wrench', $T['service_billed'], $T['service_paid'], $T['service_balance'], 'invoices'];
            if ($A['purchases'] || $A['legacy_sales']) {
                $fin = array_sum(array_column($A['purchases'], 'financed'));
                $acc[] = ['Vehicle purchases', $buyCount . ' car' . ($buyCount === 1 ? '' : 's') . ($fin > 0 ? ' · KES ' . $k($fin) . ' financed' : ''), 'violet', 'fa-key', $T['vehicle_value'], $T['vehicle_paid'], $T['vehicle_balance'], 'purchases'];
            }
            if ($T['charges_total'] > 0)
                $acc[] = ['Registration & charges', 'On their purchases', 'teal', 'fa-id-card', $T['charges_total'], $T['charges_paid'], $T['charges_balance'], 'purchases'];
            if ($A['credit'])
                $acc[] = ['Finance plans', count($A['credit']) . ' plan' . (count($A['credit']) === 1 ? '' : 's') . ($T['finance_overdue'] > 0.5 ? ' · KES ' . $k($T['finance_overdue']) . ' overdue' : ''), 'indigo', 'fa-hand-holding-dollar', $T['finance_due'], $T['finance_paid'], $T['finance_balance'], 'purchases'];
            ?>
            <?php if ($acc): ?>
            <div class="acx-acc">
                <?php foreach ($acc as [$nm, $sub, $tone, $icon, $bill, $paid, $bal, $tab]): $pct = $bill > 0 ? min(100, round($paid / $bill * 100)) : 100; ?>
                <div class="acx-accrow t-<?= $tone ?>">
                    <span class="ic"><i class="fa <?= $icon ?>"></i></span>
                    <div class="nm"><b><a href="#<?= $tab ?>" data-acx-go="<?= $tab ?>" class="text-reset text-decoration-none"><?= e($nm) ?></a></b><span><?= e($sub) ?></span><div class="bar"><i style="width:<?= (int)$pct ?>%"></i></div></div>
                    <div class="v billed"><small>Charged</small><b><?= $k($bill) ?></b></div>
                    <div class="v paid"><small>Paid</small><b><?= $k($paid) ?></b></div>
                    <div class="v"><small><?= $bal < -0.5 ? 'In credit' : 'Balance' ?></small><b class="<?= $bal > 0.5 ? 'due' : 'clear' ?>"><?= $k(abs($bal)) ?></b></div>
                </div>
                <?php endforeach; ?>
                <div class="acx-accrow total t-slate">
                    <span class="ic"><i class="fa fa-wallet"></i></span>
                    <div class="nm"><b>All accounts</b><span>Every shilling paid, and every balance, in KES</span></div>
                    <div class="v billed"></div>
                    <div class="v paid"><small>Paid</small><b><?= $k($T['spent']) ?></b></div>
                    <div class="v"><small><?= $T['owed'] < -0.5 ? 'In credit' : 'Owed' ?></small><b class="<?= $T['owed'] > 0.5 ? 'due' : 'clear' ?>"><?= $k(abs($T['owed'])) ?></b></div>
                </div>
            </div>
            <?php else: $empty('fa-wallet', 'No money on this account yet', 'Invoices, purchases and payments will show here as soon as there are any.'); endif; ?>
        </div>

        <div class="acx-panel">
            <div class="acx-ph"><div><h3><span class="ic t-emerald" style="--t:16,185,129;--ti:#059669"><i class="fa fa-chart-column"></i></span>Payments, last 12 months</h3><p>Every payment received from this client, by month (KES).</p></div>
                <div class="r"><span class="acx-chip t-emerald"><i class="fa fa-sack-dollar"></i>KES <?= $k(array_sum($chartData['paid'])) ?> in 12 months</span></div></div>
            <div class="acx-chart"><canvas id="acxChart" aria-label="Payments by month"></canvas></div>
        </div>
    </div>

    <div>
        <div class="acx-panel">
            <div class="acx-ph"><div><h3><span class="ic"><i class="fa fa-file-invoice"></i></span>Run a statement</h3></div></div>
            <div class="acx-stmt">
                <div style="font-size:12.5px;color:var(--text-3)">Every account, with opening and closing balances, ready to print, download or e-mail.</div>
                <div class="acx-presets">
                    <?php foreach ($presets as $lbl => [$f, $t]): ?>
                    <a href="<?= e($stmtUrl($f, $t)) ?>" target="_blank"><?= e($lbl) ?></a>
                    <?php endforeach; ?>
                </div>
                <form class="acx-range" action="statement.php" method="get" target="_blank">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <div><label>From</label><input type="date" name="from" class="form-control form-control-sm" value="<?= e(date('Y-01-01', $t0)) ?>"></div>
                    <div><label>To</label><input type="date" name="to" class="form-control form-control-sm" value="<?= e($today) ?>"></div>
                    <button class="acx-sbtn pri go"><i class="fa fa-arrow-right"></i>Run</button>
                </form>
            </div>
        </div>

        <div class="acx-panel">
            <div class="acx-ph"><div><h3><span class="ic"><i class="fa fa-address-card"></i></span>Client details</h3></div>
                <?php if (canEditDelete()): ?><div class="r"><a href="edit.php?id=<?= $id ?>" class="acx-sbtn sm"><i class="fa fa-pen"></i>Edit</a></div><?php endif; ?></div>
            <dl class="acx-facts">
                <dt>Phone</dt><dd><?= e($client['phone'] ?: '—') ?></dd>
                <dt>E-mail</dt><dd><?= e($client['email'] ?: '—') ?></dd>
                <dt>National ID</dt><dd><?= e($client['id_number'] ?: '—') ?></dd>
                <dt>KRA PIN</dt><dd><?= e($client['kra_pin'] ?? '' ?: '—') ?></dd>
                <dt>Status</dt><dd><?= $st((string)($client['status'] ?: 'active')) ?></dd>
                <?php if ($manager): ?><dt>Account manager</dt><dd><?= e($manager) ?></dd><?php endif; ?>
                <dt>Client since</dt><dd><?= e(cpDate((string)$client['created_at'])) ?></dd>
                <dt>Last visit</dt><dd><?= $lastVisit ? e(cpDate($lastVisit)) : '—' ?></dd>
                <dt>Portal</dt><dd><?= $portalLive ? 'Active' . (!empty($client['portal_last_login']) ? ' · last in ' . e(cpDate((string)$client['portal_last_login'])) : '') : (!empty($client['portal_enabled']) ? 'No password yet' : 'Not enabled') ?></dd>
            </dl>
            <?php if (!empty($client['notes'])): ?><div class="acx-note"><?= e($client['notes']) ?></div><?php endif; ?>
        </div>

        <div class="acx-panel">
            <div class="acx-ph"><div><h3><span class="ic"><i class="fa fa-wave-square"></i></span>Recent activity</h3></div></div>
            <?php if ($tl): ?>
            <ul class="acx-tl">
                <?php foreach ($tl as $t): ?>
                <li class="t-<?= e($t['tone']) ?>">
                    <span class="ic"><i class="fa <?= e($t['icon']) ?>"></i></span>
                    <div class="tx"><b><?= $t['href'] ? '<a href="' . e($t['href']) . '"' . ($t['href'][0] === '#' ? ' data-acx-go="' . e(substr($t['href'], 1)) . '"' : '') . '>' . e($t['title']) . '</a>' : e($t['title']) ?></b><span><?= e($t['sub']) ?></span></div>
                    <time><?= e(cpDate($t['at'], 'j M')) ?></time>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php else: $empty('fa-wave-square', 'Nothing yet', 'Bookings, invoices, payments and messages will appear here.'); endif; ?>
        </div>
    </div>
</div>
</div>

<!-- ═══ Cars ═══════════════════════════════════════════════════════════════ -->
<div class="tab-pane fade" id="acx-cars" role="tabpanel">
<div class="acx-panel">
    <div class="acx-ph">
        <div><h3><span class="ic"><i class="fa fa-car"></i></span>Their cars</h3><p>Cars on their record, bought from us, reserved, on order or being sold with us.</p></div>
        <?php if (canWrite('cars') || canWrite('clients')): ?>
        <div class="r"><a href="<?= BASE_URL ?>/modules/clients/add_vehicle.php?id=<?= $id ?>" class="acx-sbtn pri"><i class="fa fa-plus"></i><?= $cars ? 'Add another vehicle' : 'Add vehicle' ?></a></div>
        <?php endif; ?>
    </div>
    <?php if ($cars): ?>
    <div class="acx-cars">
        <?php foreach ($cars as $c): [$rl, $rt, $ri] = caCarRole((string)$c['role']); $ph = cpPhotoUrl($c['photo'] ?? null); ?>
        <article class="acx-car t-<?= $rt ?>">
            <div class="ph">
                <?php if ($ph): ?><img src="<?= e($ph) ?>" alt="" loading="lazy"><?php else: ?><span class="none"><i class="fa fa-car-side"></i></span><?php endif; ?>
                <span class="acx-chip t-<?= $rt ?>"><i class="d"></i><?= e($rl) ?></span>
                <?php if (!empty($c['registration_number'])): ?><span class="plate"><?= e($c['registration_number']) ?></span><?php endif; ?>
            </div>
            <div class="bd">
                <b><?= e(cpCarName($c) ?: 'Vehicle') ?></b>
                <div class="meta">
                    <?php if (!empty($c['color'])): ?><span><i class="fa fa-palette"></i><?= e($c['color']) ?></span><?php endif; ?>
                    <?php if (!empty($c['mileage'])): ?><span><i class="fa fa-gauge"></i><?= $k($c['mileage']) ?> km</span><?php endif; ?>
                    <?php if (!empty($c['chassis_number'])): ?><span title="Chassis"><i class="fa fa-barcode"></i><?= e($c['chassis_number']) ?></span><?php endif; ?>
                    <span><i class="fa fa-screwdriver-wrench"></i><?= (int)$c['visits'] ?> visit<?= (int)$c['visits'] === 1 ? '' : 's' ?></span>
                    <?php if (!empty($c['last_service'])): ?><span><i class="fa fa-calendar"></i>Last service <?= e(cpDate((string)$c['last_service'])) ?></span><?php endif; ?>
                </div>
            </div>
            <div class="ft">
                <a href="<?= BASE_URL ?>/modules/cars/view.php?id=<?= (int)$c['id'] ?>" class="acx-sbtn sm"><i class="fa fa-eye"></i>Open</a>
                <?php if (canWrite('service_bookings')): ?>
                <a href="<?= BASE_URL ?>/modules/service_bookings/add.php?client_id=<?= $id ?>&amp;car_id=<?= (int)$c['id'] ?>" class="acx-sbtn sm"><i class="fa fa-calendar-plus"></i>Book service</a>
                <?php endif; ?>
            </div>
        </article>
        <?php endforeach; ?>
    </div>
    <?php else:
        $empty('fa-car', 'No cars yet', 'Cars they own, buy or reserve will appear here.',
               (canWrite('cars') || canWrite('clients')) ? '<a href="' . BASE_URL . '/modules/clients/add_vehicle.php?id=' . $id . '" class="acx-sbtn pri"><i class="fa fa-plus"></i>Register their first vehicle</a>' : '');
    endif; ?>
</div>
</div>

<!-- ═══ Bookings ═══════════════════════════════════════════════════════════ -->
<div class="tab-pane fade" id="acx-bookings" role="tabpanel">
<div class="acx-panel">
    <div class="acx-ph">
        <div><h3><span class="ic"><i class="fa fa-calendar-check"></i></span>Service bookings</h3><p>Every visit to the workshop, and where each one stands.</p></div>
        <?php if (canWrite('service_bookings')): ?><div class="r"><a href="<?= BASE_URL ?>/modules/service_bookings/add.php?client_id=<?= $id ?>" class="acx-sbtn pri"><i class="fa fa-calendar-plus"></i>Book service</a></div><?php endif; ?>
    </div>
    <?php if ($bookings): ?>
    <div class="acx-tw"><table class="acx-t">
        <thead><tr><th>Booking</th><th>Date</th><th>Vehicle</th><th>Service</th><th>Where it stands</th><th class="r"></th></tr></thead>
        <tbody>
        <?php foreach ($bookings as $b): [, $lbl, $tone] = cpBookingStage($b);
            $veh = cpCarName($b) ?: trim(($b['car_make'] ?? '') . ' ' . ($b['car_model'] ?? ''));
            $reg = $b['registration_number'] ?: ($b['car_registration'] ?? ''); ?>
        <tr>
            <td class="ref"><a href="<?= BASE_URL ?>/modules/service_bookings/view.php?id=<?= (int)$b['id'] ?>"><?= e($b['booking_number']) ?></a><?php if (!empty($b['job_number'])): ?><span class="sub">Job <?= e($b['job_number']) ?></span><?php endif; ?></td>
            <td><?= e(cpDate($b['preferred_date'] ?: $b['booking_date'] ?: (string)$b['created_at'])) ?><?php if (!empty($b['preferred_time'])): ?><span class="sub"><?= e(substr((string)$b['preferred_time'], 0, 5)) ?></span><?php endif; ?></td>
            <td><?= e($veh ?: '—') ?><?php if ($reg): ?><span class="sub"><?= e($reg) ?></span><?php endif; ?></td>
            <td><?= e(ucwords(str_replace('_', ' ', (string)($b['service_type'] ?: 'Service')))) ?><?php if (!empty($b['description'])): ?><span class="sub"><?= e(mb_strimwidth((string)$b['description'], 0, 60, '…')) ?></span><?php endif; ?></td>
            <td><?= $chip($lbl, $tone) ?></td>
            <td class="r"><a href="<?= BASE_URL ?>/modules/service_bookings/view.php?id=<?= (int)$b['id'] ?>" class="acx-sbtn ico" title="Open"><i class="fa fa-arrow-right"></i></a></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php else: $empty('fa-calendar-check', 'No bookings yet', 'Book them in for a service and it will show here.'); endif; ?>
</div>
</div>

<!-- ═══ Quotations ═════════════════════════════════════════════════════════ -->
<div class="tab-pane fade" id="acx-quotes" role="tabpanel">
<div class="acx-panel">
    <div class="acx-ph"><div><h3><span class="ic"><i class="fa fa-file-lines"></i></span>Quotations</h3><p>Every quotation given to this client.</p></div>
        <?php if ($quotes): ?><div class="r"><span class="acx-chip t-sky">KES <?= $k(array_sum(array_column($quotes, 'total'))) ?> quoted</span></div><?php endif; ?></div>
    <?php if ($quotes): ?>
    <div class="acx-tw"><table class="acx-t">
        <thead><tr><th>Quotation</th><th>Date</th><th>Vehicle</th><th>Valid until</th><th>Status</th><th class="r">Total</th><th class="r"></th></tr></thead>
        <tbody>
        <?php foreach ($quotes as $q): $expired = !empty($q['valid_until']) && $q['valid_until'] < $today && in_array($q['status'], ['draft', 'sent'], true); ?>
        <tr>
            <td class="ref"><a href="<?= BASE_URL ?>/modules/quotations/view.php?id=<?= (int)$q['id'] ?>"><?= e($q['quotation_number']) ?></a></td>
            <td><?= e(cpDate((string)$q['date'])) ?></td>
            <td><?= e(cpCarName($q) ?: '—') ?><?php if (!empty($q['registration_number'])): ?><span class="sub"><?= e($q['registration_number']) ?></span><?php endif; ?></td>
            <td class="<?= $expired ? 'due' : '' ?>"><?= $q['valid_until'] ? e(cpDate((string)$q['valid_until'])) : '—' ?></td>
            <td><?= $expired ? $chip('Expired', 'slate') : $st((string)$q['status']) ?></td>
            <td class="r"><b><?= money((float)$q['total']) ?></b></td>
            <td class="r"><div class="acts">
                <a href="<?= BASE_URL ?>/modules/quotations/view.php?id=<?= (int)$q['id'] ?>" class="acx-sbtn ico" title="Open"><i class="fa fa-eye"></i></a>
                <a href="<?= BASE_URL ?>/modules/quotations/print.php?id=<?= (int)$q['id'] ?>" target="_blank" class="acx-sbtn ico" title="Print"><i class="fa fa-print"></i></a>
                <a href="<?= BASE_URL ?>/modules/quotations/download_pdf.php?id=<?= (int)$q['id'] ?>" target="_blank" class="acx-sbtn ico" title="PDF"><i class="fa fa-file-pdf"></i></a>
            </div></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php else: $empty('fa-file-lines', 'No quotations yet', 'Quotations raised for this client will show here.'); endif; ?>
</div>
</div>

<!-- ═══ Invoices ═══════════════════════════════════════════════════════════ -->
<div class="tab-pane fade" id="acx-invoices" role="tabpanel">
<div class="acx-panel">
    <div class="acx-ph"><div><h3><span class="ic"><i class="fa fa-file-invoice-dollar"></i></span>Invoices</h3><p>Workshop and service invoices, what was paid on each and what is left.</p></div>
        <div class="r"><a href="<?= e($stmtUrl('', '')) ?>" target="_blank" class="acx-sbtn"><i class="fa fa-file-invoice"></i>Statement</a></div></div>
    <?php if ($invoices): $tTot = 0; $tPaid = 0; ?>
    <div class="acx-tw"><table class="acx-t">
        <thead><tr><th>Invoice</th><th>Date</th><th>Vehicle</th><th>Status</th><th class="r">Total</th><th class="r">Paid</th><th class="r">Balance</th><th class="r"></th></tr></thead>
        <tbody>
        <?php foreach ($invoices as $i):
            $cx = $i['status'] === 'cancelled';
            $bal = (float)$i['total'] - (float)$i['amount_paid'];
            if (!$cx) { $tTot += (float)$i['total']; $tPaid += (float)$i['amount_paid']; }
            $pct = (float)$i['total'] > 0 ? min(100, round((float)$i['amount_paid'] / (float)$i['total'] * 100)) : 0;
            $late = !$cx && $bal > 0.5 && !empty($i['due_date']) && $i['due_date'] < $today; ?>
        <tr class="<?= $cx ? 'void' : '' ?>">
            <td class="ref"><a href="<?= BASE_URL ?>/modules/invoices/view.php?id=<?= (int)$i['id'] ?>"><?= e($i['invoice_number']) ?></a></td>
            <td><?= e(cpDate((string)$i['date'])) ?><?php if (!empty($i['due_date'])): ?><span class="sub <?= $late ? 'due' : '' ?>">Due <?= e(cpDate((string)$i['due_date'])) ?></span><?php endif; ?></td>
            <td><?= e(cpCarName($i) ?: '—') ?><?php if (!empty($i['registration_number'])): ?><span class="sub"><?= e($i['registration_number']) ?></span><?php endif; ?></td>
            <td><?= $late ? $chip('Overdue', 'rose') : $st((string)$i['status']) ?></td>
            <td class="r"><?= money((float)$i['total']) ?></td>
            <td class="r paid"><?= money((float)$i['amount_paid']) ?><span class="acx-mini"><i style="width:<?= (int)$pct ?>%"></i></span></td>
            <td class="r <?= !$cx && $bal > 0.5 ? 'due' : '' ?>"><?= $cx ? '—' : money(max(0, $bal)) ?></td>
            <td class="r"><div class="acts">
                <?php if (!$cx && $bal > 0.5 && canWrite('payments')): ?>
                <a href="<?= BASE_URL ?>/modules/payments/add.php?invoice_id=<?= (int)$i['id'] ?>" class="acx-sbtn ico" title="Record a payment"><i class="fa fa-money-bill-wave"></i></a>
                <?php endif; ?>
                <a href="<?= BASE_URL ?>/modules/invoices/print.php?id=<?= (int)$i['id'] ?>" target="_blank" class="acx-sbtn ico" title="Print"><i class="fa fa-print"></i></a>
                <a href="<?= BASE_URL ?>/modules/invoices/download_pdf.php?id=<?= (int)$i['id'] ?>" target="_blank" class="acx-sbtn ico" title="PDF"><i class="fa fa-file-pdf"></i></a>
            </div></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td colspan="4">Total (excluding cancelled)</td><td class="r"><?= money($tTot) ?></td><td class="r paid"><?= money($tPaid) ?></td><td class="r <?= $tTot - $tPaid > 0.5 ? 'due' : '' ?>"><?= money(max(0, $tTot - $tPaid)) ?></td><td></td></tr></tfoot>
    </table></div>
    <?php else: $empty('fa-file-invoice-dollar', 'No invoices yet', 'Invoices raised for this client will show here.'); endif; ?>
</div>
</div>

<!-- ═══ Receipts ═══════════════════════════════════════════════════════════ -->
<div class="tab-pane fade" id="acx-receipts" role="tabpanel">
<div class="acx-panel">
    <div class="acx-ph"><div><h3><span class="ic"><i class="fa fa-receipt"></i></span>Receipts</h3><p>Every payment they have made: service, deposits, charges and finance instalments.</p></div>
        <div class="r"><span class="acx-chip t-emerald"><i class="fa fa-sack-dollar"></i>KES <?= $k($T['spent']) ?> paid</span></div></div>
    <?php if ($receipts): $methods = ['mpesa' => 'M-Pesa', 'bank' => 'Bank', 'cheque' => 'Cheque', 'cash' => 'Cash', 'card' => 'Card']; ?>
    <div class="acx-tw"><table class="acx-t">
        <thead><tr><th>Date</th><th>Receipt</th><th>Kind</th><th>For</th><th>Method</th><th class="r">Amount</th><th class="r"></th></tr></thead>
        <tbody>
        <?php foreach ($receipts as $r): $ok = $r['status'] === 'confirmed'; ?>
        <tr class="<?= $r['status'] === 'reversed' ? 'void' : '' ?>">
            <td><?= e(cpDate($r['date'])) ?></td>
            <td class="ref"><?= e($r['ref'] ?: '—') ?></td>
            <td><?= $chip($r['kind'], $r['tone']) ?><?php if (!$ok): ?> <?= $st($r['status']) ?><?php endif; ?></td>
            <td><?= e($r['for'] ?: '—') ?></td>
            <td class="mut"><?= e($methods[strtolower($r['method'])] ?? ucwords(str_replace('_', ' ', $r['method'] ?: '—'))) ?></td>
            <td class="r <?= $ok ? 'paid' : 'mut' ?>"><?= money($r['amount']) ?></td>
            <td class="r"><?php if ($r['href']): ?><a href="<?= e($r['href']) ?>" target="_blank" class="acx-sbtn sm"><i class="fa fa-print"></i>Receipt</a><?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
        <?php $rTot = array_sum(array_map(static fn($r) => $r['status'] === 'confirmed' ? $r['amount'] : 0, $receipts)); ?>
        <tfoot><tr><td colspan="5">Total received</td><td class="r paid"><?= money($rTot) ?></td><td></td></tr></tfoot>
    </table></div>
    <?php if ($T['spent'] - $rTot > 0.5): ?>
    <div class="acx-note" style="margin:14px 20px 18px"><i class="fa fa-circle-info me-1"></i>A further <?= money($T['spent'] - $rTot) ?> is recorded as paid directly on invoices, without a receipt behind it. It counts towards what they have spent, and shows on the statement as "Paid on invoice".</div>
    <?php endif; ?>
    <?php else: $empty('fa-receipt', 'No payments yet', 'Every payment they make, of any kind, will show here with its receipt.'); endif; ?>
</div>
</div>

<!-- ═══ Purchases & finance ════════════════════════════════════════════════ -->
<div class="tab-pane fade" id="acx-purchases" role="tabpanel">
<?php if ($A['purchases']): ?>
<div class="acx-panel">
    <div class="acx-ph"><div><h3><span class="ic t-violet" style="--t:139,92,246;--ti:#7c3aed"><i class="fa fa-key"></i></span>Car purchases</h3><p>Each car they are buying or have bought, the money on it and the road to delivery.</p></div></div>
    <div class="acx-buys">
        <?php foreach ($A['purchases'] as $p): $l = $p['lead']; $car = $p['car'] ?? []; $ph = cpPhotoUrl($car['photo'] ?? null); [$sl, $stone] = cpStatus((string)$l['stage']); ?>
        <div class="acx-buy">
            <div class="ph"><?php if ($ph): ?><img src="<?= e($ph) ?>" alt="" loading="lazy"><?php else: ?><span class="none"><i class="fa fa-car-side"></i></span><?php endif; ?></div>
            <div class="bd">
                <div class="hd">
                    <div><b><?= e(cpCarName($car) ?: ($l['interested_in'] ?: 'Vehicle')) ?></b>
                        <span class="s"><?= !empty($car['registration_number']) ? e($car['registration_number']) . ' · ' : '' ?><?= !empty($l['manager_name']) ? 'Handled by ' . e($l['manager_name']) : '' ?><?= !empty($l['deposit_date']) ? ' · since ' . e(cpDate((string)$l['deposit_date'])) : '' ?></span></div>
                    <div class="d-flex gap-2 align-items-center"><?= $chip($sl, $stone) ?><?php if ($p['credit']): ?><?= $chip('On finance', 'indigo', 'fa-hand-holding-dollar') ?><?php endif; ?></div>
                </div>
                <div class="acx-nums">
                    <div class="acx-num"><small>Price</small><b><?= $k($p['price']) ?></b></div>
                    <div class="acx-num"><small>Paid on the car</small><b><?= $k($p['paid']) ?></b></div>
                    <div class="acx-num"><small><?= $p['financed'] > 0 ? 'Financed' : 'Balance' ?></small><b class="<?= $p['financed'] > 0 ? '' : ($p['vehicle_balance'] > 0.5 ? 'due' : 'clear') ?>"><?= $k($p['financed'] > 0 ? $p['financed'] : $p['vehicle_balance']) ?></b></div>
                    <div class="acx-num"><small>Charges</small><b class="<?= $p['charge_balance'] > 0.5 ? 'due' : '' ?>"><?= $p['charge_total'] > 0 ? $k($p['charge_paid']) . ' / ' . $k($p['charge_total']) : '—' ?></b></div>
                </div>
                <div class="acx-steps" title="<?= e(($p['steps'][$p['now']]['label'] ?? 'Delivered')) ?>"><?php foreach ($p['steps'] as $s): ?><i class="<?= e($s['state']) ?>"></i><?php endforeach; ?></div>
                <div class="ft">
                    <span><i class="fa fa-route me-1"></i><?= e($p['steps'][$p['now']]['label'] ?? 'Delivered') ?><?= isset($p['steps'][$p['now']]) ? ': ' . e($p['steps'][$p['now']]['sub']) : '' ?></span>
                    <span class="d-flex gap-2">
                        <?php if ($p['deposit_rows']): ?><a href="<?= BASE_URL ?>/modules/crm/deposit_receipt.php?lead_id=<?= (int)$l['id'] ?>" target="_blank" class="acx-sbtn sm"><i class="fa fa-receipt"></i>Deposit receipt</a><?php endif; ?>
                        <?php if (canAccess('crm')): ?><a href="<?= BASE_URL ?>/modules/crm/view_lead.php?id=<?= (int)$l['id'] ?>" class="acx-sbtn sm"><i class="fa fa-arrow-right"></i>Open the deal</a><?php endif; ?>
                    </span>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php if ($A['credit']): ?>
<div class="acx-panel">
    <div class="acx-ph"><div><h3><span class="ic t-indigo" style="--t:99,102,241;--ti:#4f46e5"><i class="fa fa-hand-holding-dollar"></i></span>Finance plans</h3><p>Instalment plans, what has been paid and what is next.</p></div></div>
    <div class="acx-buys">
        <?php foreach ($A['credit'] as $a): $over = $a['overdue'] > 0.5; ?>
        <div class="acx-buy" style="grid-template-columns:minmax(0,1fr)">
            <div class="bd">
                <div class="hd">
                    <div><b><?= e($a['reference'] ?: 'Plan #' . $a['id']) ?> · <?= e(cpCarName($a) ?: (string)($a['ext_vehicle'] ?? 'Vehicle')) ?></b>
                        <span class="s"><?= (int)$a['installments'] ?> instalments of KES <?= $k($a['monthly_payment']) ?> · from <?= e(cpDate((string)$a['first_due_date'])) ?></span></div>
                    <div class="d-flex gap-2"><?= $over ? $chip('KES ' . $k($a['overdue']) . ' overdue', 'rose', 'fa-triangle-exclamation') : $st((string)$a['status']) ?></div>
                </div>
                <div class="acx-nums">
                    <div class="acx-num"><small>Repayable</small><b><?= $k($a['due_total']) ?></b></div>
                    <div class="acx-num"><small>Paid</small><b class="clear"><?= $k($a['paid_total']) ?></b></div>
                    <div class="acx-num"><small>Balance</small><b class="<?= $a['balance'] > 0.5 ? 'due' : 'clear' ?>"><?= $k($a['balance']) ?></b></div>
                    <div class="acx-num"><small>Next due</small><b><?= $a['next'] ? e(cpDate((string)$a['next']['due_date'], 'j M')) . ' · ' . $k($a['next']['left']) : '—' ?></b></div>
                </div>
                <div class="acx-prog"><i style="width:<?= (int)$a['pct'] ?>%"></i></div>
                <div class="ft"><span><?= (int)$a['pct'] ?>% repaid · <?= count($a['payments']) ?> payment<?= count($a['payments']) === 1 ? '' : 's' ?></span>
                    <?php if (canAccess('installments')): ?><a href="<?= BASE_URL ?>/modules/finance/account.php?id=<?= (int)$a['id'] ?>" class="acx-sbtn sm"><i class="fa fa-arrow-right"></i>Open the account</a><?php endif; ?></div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<?php if ($A['legacy_sales']): ?>
<div class="acx-panel">
    <div class="acx-ph"><div><h3><span class="ic"><i class="fa fa-tag"></i></span>Sales on record</h3><p>Car sales recorded against this client in the sales book.</p></div></div>
    <div class="acx-tw"><table class="acx-t">
        <thead><tr><th>Sale</th><th>Vehicle</th><th>Date</th><th>Payment</th><th class="r">Price</th><th class="r">Balance</th><th class="r"></th></tr></thead>
        <tbody>
        <?php foreach ($A['legacy_sales'] as $s):
            $pb = match ($s['payment_status'] ?? '') { 'paid_full' => ['Paid', 'emerald'], 'partial' => ['Part paid', 'amber'], 'financed' => ['Financed', 'indigo'], default => ['Pending', 'slate'] }; ?>
        <tr>
            <td class="ref"><?= e($s['sale_number']) ?></td>
            <td><?= e(cpCarName($s)) ?><?php if (!empty($s['chassis_number'])): ?><span class="sub"><?= e($s['chassis_number']) ?></span><?php endif; ?></td>
            <td><?= e(cpDate((string)$s['sale_date'])) ?></td>
            <td><?= $chip($pb[0], $pb[1]) ?></td>
            <td class="r"><?= money((float)$s['sale_price']) ?></td>
            <td class="r <?= $s['balance'] > 0.5 ? 'due' : '' ?>"><?= money($s['balance']) ?></td>
            <td class="r"><div class="acts">
                <?php if (canAccess('sales')): ?><a href="<?= BASE_URL ?>/modules/sales/view.php?id=<?= (int)$s['id'] ?>" class="acx-sbtn ico" title="Open"><i class="fa fa-eye"></i></a><?php endif; ?>
                <?php if (empty($s['client_id']) && $canEditClient): ?>
                <form method="POST" class="d-inline" onsubmit="return confirm('Link this sale to this client account?')">
                    <?= csrfField() ?><input type="hidden" name="link_sale_id" value="<?= (int)$s['id'] ?>">
                    <button class="acx-sbtn ico" title="Link this sale to the client"><i class="fa fa-link"></i></button>
                </form>
                <?php endif; ?>
            </div></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>
<?php endif; ?>

<?php if ($A['consignments']): ?>
<div class="acx-panel">
    <div class="acx-ph"><div><h3><span class="ic t-amber" style="--t:245,158,11;--ti:#d97706"><i class="fa fa-handshake"></i></span>Selling with us</h3><p>Cars this client has given us to sell, or traded in.</p></div></div>
    <div class="acx-tw"><table class="acx-t">
        <thead><tr><th>Reference</th><th>Vehicle</th><th>Since</th><th>Status</th><th class="r">Listed at</th><th class="r">Payout</th><th class="r"></th></tr></thead>
        <tbody>
        <?php foreach ($A['consignments'] as $c): ?>
        <tr>
            <td class="ref"><?= e($c['reference'] ?: '#' . $c['id']) ?><span class="sub"><?= e(ucwords(str_replace('_', ' ', (string)$c['deal_type']))) ?></span></td>
            <td><?= e(cpCarName($c) ?: '—') ?><?php if (!empty($c['registration_number'])): ?><span class="sub"><?= e($c['registration_number']) ?></span><?php endif; ?></td>
            <td><?= e(cpDate((string)($c['agreement_date'] ?: $c['created_at']))) ?></td>
            <td><?= $st((string)$c['status']) ?></td>
            <td class="r"><?= (float)$c['listing_price'] > 0 ? money((float)$c['listing_price']) : '—' ?></td>
            <td class="r"><?= (float)$c['payout_amount'] > 0 ? money((float)$c['payout_amount']) . ($c['payout_status'] ? '<span class="sub">' . e(ucfirst((string)$c['payout_status'])) . '</span>' : '') : '—' ?></td>
            <td class="r"><?php if (canAccess('trade_in')): ?><a href="<?= BASE_URL ?>/modules/trade_in/view.php?id=<?= (int)$c['id'] ?>" class="acx-sbtn ico" title="Open"><i class="fa fa-arrow-right"></i></a><?php endif; ?></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
</div>
<?php endif; ?>

<?php if (!$buyN): ?>
<div class="acx-panel"><?php $empty('fa-key', 'No purchases or finance yet', 'Cars they reserve, buy, finance or sell with us will show here.'); ?></div>
<?php endif; ?>
</div>

<!-- ═══ Documents ══════════════════════════════════════════════════════════ -->
<div class="tab-pane fade" id="acx-documents" role="tabpanel">
<div class="acx-panel">
    <div class="acx-ph"><div><h3><span class="ic"><i class="fa fa-file-signature"></i></span>Signed documents</h3><p>The paperwork from their purchases: agreements, IDs, forms they signed.</p></div></div>
    <?php if ($signedDocs): ?>
    <div class="acx-docs">
        <?php foreach ($signedDocs as $d):
            $ext = strtolower(pathinfo((string)$d['file_name'], PATHINFO_EXTENSION));
            [$ico, $tone] = in_array($ext, ['jpg','jpeg','png','gif','webp'], true) ? ['fa-file-image', 'violet'] : ($ext === 'pdf' ? ['fa-file-pdf', 'rose'] : ['fa-file-lines', 'sky']); ?>
        <div class="acx-doc t-<?= $tone ?>">
            <span class="ic"><i class="fa <?= $ico ?>"></i></span>
            <div class="tx">
                <a href="<?= BASE_URL ?>/modules/crm/document_file.php?id=<?= (int)$d['id'] ?>&view=1" target="_blank" rel="noopener"><?= e((string)$d['title']) ?></a>
                <span><?= e($docTypes[$d['doc_type']] ?? 'Document') ?><?= !empty($d['vehicle']) && trim((string)$d['vehicle']) !== '' ? ' · ' . e(trim((string)$d['vehicle'])) : '' ?><?= ($sz = leadDocSize((int)$d['file_size'])) ? ' · ' . $sz : '' ?> · <?= e(cpDate((string)$d['created_at'])) ?></span>
            </div>
            <a href="<?= BASE_URL ?>/modules/crm/document_file.php?id=<?= (int)$d['id'] ?>" class="acx-sbtn ico" title="Download"><i class="fa fa-download"></i></a>
        </div>
        <?php endforeach; ?>
    </div>
    <?php else: $empty('fa-file-signature', 'No signed documents', 'Documents from their purchases are filed here when the car is delivered.'); endif; ?>
</div>
<?php if ($carDocs): ?>
<div class="acx-panel">
    <div class="acx-ph"><div><h3><span class="ic"><i class="fa fa-car"></i></span>Vehicle documents</h3><p>Logbooks, insurance and other papers on their cars.</p></div></div>
    <div class="acx-docs">
        <?php foreach ($carDocs as $d): $exp = !empty($d['expiry_date']) && $d['expiry_date'] < $today; ?>
        <div class="acx-doc <?= $exp ? 't-rose' : 't-teal' ?>">
            <span class="ic"><i class="fa fa-file-shield"></i></span>
            <div class="tx">
                <a href="<?= BASE_URL ?>/modules/car_documents/download.php?id=<?= (int)$d['id'] ?>&view=1" target="_blank" rel="noopener"><?= e((string)($d['title'] ?: $d['file_name'])) ?></a>
                <span><?= e(cpCarName($d)) ?><?= !empty($d['expiry_date']) ? ' · ' . ($exp ? 'expired ' : 'expires ') . e(cpDate((string)$d['expiry_date'])) : '' ?></span>
            </div>
            <a href="<?= BASE_URL ?>/modules/car_documents/download.php?id=<?= (int)$d['id'] ?>" class="acx-sbtn ico" title="Download"><i class="fa fa-download"></i></a>
        </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>
</div>

<!-- ═══ Messages ═══════════════════════════════════════════════════════════ -->
<div class="tab-pane fade" id="acx-messages" role="tabpanel">
<div class="acx-grid">
    <div class="acx-panel">
        <div class="acx-ph"><div><h3><span class="ic"><i class="fa fa-paper-plane"></i></span>Send a message</h3><p>One message, on every channel you tick. It is kept on their account either way.</p></div></div>
        <form method="POST" class="acx-pb acx-compose" id="acxCompose">
            <?= csrfField() ?>
            <input type="hidden" name="send_notice" value="1">
            <label class="fl">Send by</label>
            <div class="acx-chans">
                <?php foreach ($chanMeta as $ch => [$lbl, $icon, $col]): $c = $chan[$ch]; $on = $c['ok'] && $ch !== 'sms'; ?>
                <label class="acx-chan <?= $c['ok'] ? '' : 'off' ?>" style="--c:<?= e($col) ?>" title="<?= e($c['ok'] ? $c['to'] : $c['why']) ?>">
                    <input type="checkbox" name="channels[]" value="<?= $ch ?>" <?= $on ? 'checked' : '' ?> <?= $c['ok'] ? '' : 'disabled' ?> data-ch="<?= $ch ?>">
                    <span class="bx">
                        <span class="tp"><span class="ic"><i class="<?= str_starts_with($icon, 'fab') ? $icon : 'fa ' . $icon ?>"></i></span><span class="ck"><i class="fa fa-check"></i></span></span>
                        <b><?= e($lbl) ?></b>
                        <span><?= e($c['ok'] ? ($c['to'] ?: 'Ready') : $c['why']) ?></span>
                    </span>
                </label>
                <?php endforeach; ?>
            </div>

            <label class="fl">Start from a template</label>
            <div class="acx-tpls">
                <?php foreach ($templates as $key => [$lbl, $icon]): ?>
                <button type="button" data-tpl="<?= e($key) ?>"><i class="fa <?= e($icon) ?>"></i><?= e($lbl) ?></button>
                <?php endforeach; ?>
            </div>

            <div class="mb-3">
                <label class="fl" for="acxSubj">Subject</label>
                <input type="text" id="acxSubj" name="notice_subject" class="form-control" maxlength="200" required placeholder="e.g. Your vehicle is ready for collection">
            </div>
            <div class="mb-2">
                <label class="fl" for="acxMsg">Message</label>
                <textarea id="acxMsg" name="notice_message" class="form-control" maxlength="5000" required placeholder="Write to <?= e($first) ?>…"></textarea>
            </div>
            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                <div class="form-check m-0">
                    <input class="form-check-input" type="checkbox" name="portal_button" value="1" id="acxBtn" <?= $chan['email']['ok'] ? 'checked' : 'disabled' ?>>
                    <label class="form-check-label small" for="acxBtn">Add a button to their client portal in the e-mail</label>
                </div>
                <span class="cnt" id="acxCnt" data-sms="<?= $chan['sms']['ok'] ? 1 : 0 ?>"></span>
            </div>
            <div class="acx-preview" id="acxPrev"><small><i class="fab fa-whatsapp me-1"></i>How it reads on the phone</small><div class="bub" id="acxPrevBub"></div></div>
            <div class="d-flex justify-content-end mt-3">
                <button class="acx-sbtn pri" style="height:40px;padding:0 18px"><i class="fa fa-paper-plane"></i>Send message</button>
            </div>
        </form>
    </div>

    <div class="acx-panel">
        <div class="acx-ph"><div><h3><span class="ic"><i class="fa fa-clock-rotate-left"></i></span>Everything they have been sent</h3><p>From the team and from the system, on every channel.</p></div>
            <?php if ($unread): ?><div class="r"><span class="acx-chip t-amber"><?= $unread ?> unread in portal</span></div><?php endif; ?></div>
        <?php if ($msgs): ?>
        <ul class="acx-tl" style="max-height:760px;overflow:auto">
            <?php foreach (array_slice($msgs, 0, 80) as $m): $sys = empty($m['by']) && $m['event'] !== 'manual'; ?>
            <li class="<?= $sys ? 't-sky' : 't-indigo' ?>">
                <span class="ic"><i class="fa <?= $sys ? 'fa-robot' : 'fa-user-pen' ?>"></i></span>
                <div class="tx">
                    <b><?= e((string)$m['subject']) ?></b>
                    <span><?= e($eventLabel[$m['event']] ?? 'Message') ?> · <?= $sys ? 'sent by the system' : 'by ' . e((string)($m['sender'] ?: 'the team')) ?></span>
                    <p><?= e(mb_strimwidth((string)$m['message'], 0, 260, '…')) ?></p>
                    <div class="acx-chstat">
                        <?php foreach ($m['ch'] as $c):
                            [$cl, , ] = $chanMeta[$c['channel']] ?? [ucfirst((string)$c['channel']), '', ''];
                            if ($c['status'] === 'sent') { $tone = 'emerald'; $ic = 'fa-check'; $txt = $cl . ($c['channel'] === 'portal' && isset($c['is_read']) && $c['is_read'] !== null ? ((int)$c['is_read'] ? ' · read' : ' · unread') : ''); }
                            elseif ($c['status'] === 'skipped') { $tone = 'slate'; $ic = 'fa-minus'; $txt = $cl . ' · not sent'; }
                            else { $tone = 'rose'; $ic = 'fa-xmark'; $txt = $cl . ' · failed'; } ?>
                        <span class="acx-chip t-<?= $tone ?>" title="<?= e(trim(($c['recipient'] ?? '') . ' ' . ($c['error'] ? '— ' . $c['error'] : ''))) ?>"><i class="fa <?= $ic ?>"></i><?= e($txt) ?></span>
                        <?php endforeach; ?>
                    </div>
                </div>
                <time title="<?= e((string)$m['at']) ?>"><?= e(cpDate((string)$m['at'], 'j M, H:i')) ?></time>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php else: $empty('fa-paper-plane', 'Nothing sent yet', 'Messages you send here, and the system\'s own (reservations, payments, invoices, bookings), will be listed with how each one went.'); endif; ?>
    </div>
</div>
</div>

<!-- ═══ Portal ═════════════════════════════════════════════════════════════ -->
<div class="tab-pane fade" id="acx-portal" role="tabpanel">
<div class="acx-panel">
    <div class="acx-ph"><div><h3><span class="ic"><i class="fa fa-globe"></i></span>Client portal</h3><p>Their own sign-in to see cars, bookings, invoices, payments and documents, and to book a service.</p></div>
        <div class="r"><?= $portalLive ? $chip('Active', 'emerald') : (!empty($client['portal_enabled']) ? $chip('Enabled, no password', 'amber') : $chip('Disabled', 'slate')) ?></div></div>
    <div class="acx-portal">
        <div class="acx-box">
            <h4><i class="fa fa-circle-info text-primary"></i>Access</h4>
            <dl class="acx-kv">
                <dt>Signs in with</dt><dd><?= $client['email'] ? e($client['email']) : '<span class="text-danger">No e-mail on file</span>' ?></dd>
                <dt>Address</dt><dd><a href="<?= e($portal) ?>" target="_blank" rel="noopener"><?= e(preg_replace('#^https?://#', '', $portal)) ?></a></dd>
                <dt>Signed up</dt><dd><?= !empty($client['portal_signup_at']) ? e(cpDate((string)$client['portal_signup_at'])) : '—' ?></dd>
                <dt>Verified</dt><dd><?= !empty($client['portal_verified_at']) ? e(cpDate((string)$client['portal_verified_at'])) : '—' ?></dd>
                <dt>Last signed in</dt><dd><?= !empty($client['portal_last_login']) ? e(cpDate((string)$client['portal_last_login'], 'j M Y, H:i')) : 'Never' ?></dd>
                <dt>Unread messages</dt><dd><?= $unread ?></dd>
            </dl>
            <?php if ($canEditClient): ?>
            <div class="d-flex gap-2 mt-3 flex-wrap">
                <?php if (empty($client['portal_enabled'])): ?>
                <form method="POST"><?= csrfField() ?><input type="hidden" name="portal_action" value="enable">
                    <button class="acx-sbtn pri" <?= !$client['email'] ? 'disabled' : '' ?>><i class="fa fa-toggle-on"></i>Enable the portal</button></form>
                <?php else: ?>
                <form method="POST" onsubmit="return confirm('Disable portal access for this client?')"><?= csrfField() ?><input type="hidden" name="portal_action" value="disable">
                    <button class="acx-sbtn"><i class="fa fa-toggle-off"></i>Disable the portal</button></form>
                <?php endif; ?>
                <?php if (isset($templates['welcome'])): ?><button type="button" class="acx-sbtn" data-acx-go="messages" data-tpl-go="welcome"><i class="fa fa-door-open"></i>Send a welcome message</button><?php endif; ?>
            </div>
            <?php if (!$client['email']): ?><div class="acx-warn mt-3"><i class="fa fa-triangle-exclamation me-1"></i>Add an e-mail address to the client before enabling the portal.</div><?php endif; ?>
            <?php endif; ?>
        </div>
        <?php if ($canEditClient): ?>
        <div class="acx-box">
            <h4><i class="fa fa-key text-warning"></i>Set or reset their password</h4>
            <form method="POST" onsubmit="return confirm('Set this password for client portal access?')">
                <?= csrfField() ?><input type="hidden" name="portal_action" value="set_password">
                <div class="d-flex gap-2">
                    <input type="text" name="portal_password" class="form-control" placeholder="New password (at least 6 characters)" required minlength="6" autocomplete="new-password" <?= !$client['email'] ? 'disabled' : '' ?>>
                    <button class="acx-sbtn pri" style="height:38px" <?= !$client['email'] ? 'disabled' : '' ?>><i class="fa fa-key"></i>Set</button>
                </div>
                <div class="small mt-2" style="color:var(--text-3)"><i class="fa fa-info-circle me-1"></i>Give the client their e-mail address and this password. <?= $client['portal_password'] ? 'A password is already set: this replaces it.' : 'No password has been set yet.' ?> Clients can also sign themselves up and reset it from the sign-in page.</div>
            </form>
        </div>
        <?php endif; ?>
    </div>
</div>
</div>

</div><!-- /tab-content -->
</div><!-- /acx -->

<?php include __DIR__ . '/../../includes/footer.php'; ?>
