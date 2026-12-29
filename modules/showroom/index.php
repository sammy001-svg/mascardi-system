<?php
/**
 * Website Inquiries: the inbox for what visitors send from the website.
 *
 * Two panes. On the left every inquiry, newest unanswered first, each showing
 * who, which car, what they said, and where it stands (new, answered, a lead,
 * a viewing to confirm). On the right the one that is open, with everything
 * needed to deal with it without leaving the page:
 *
 *   · reply by WhatsApp (sent from the company number, or opened in WhatsApp
 *     on this device) or by e-mail, starting from a ready-made answer;
 *   · record the client's phone number when the inquiry came without one;
 *   · confirm a viewing (the client is e-mailed the day, time and directions);
 *   · turn it into a CRM lead, or link it to the lead the client already has,
 *     and hand the lead to somebody;
 *   · the status and internal notes, and a history of every answer sent.
 *
 * The work is in _inquiries.php; the look in assets/css/inquiries.css.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../modules/cars/_slug.php';
require_once __DIR__ . '/../../includes/images.php';
require_once __DIR__ . '/_inquiries.php';
requireLogin();
// customer_relations is here because this is where website enquiries and
// viewing requests land, and they are the people notified to work them --
// being sent a request and then refused the page is no use to anybody.
// Page-scoped on purpose: it is not the whole showroom module.
canAccess('showroom') || hasRole(['admin','sales_manager','sales_officer','sales_person',
                                  'general_manager','customer_relations']) || die('Access denied.');
$pageTitle = 'Website Inquiries';
$db = getDB();
siqMigrate($db);
$me    = authUser();
$canAct = siqCanAct();
$f     = siqFilters($_GET);

/** This page again, with the filters kept and some things changed. */
$here = static function (array $over = []) use ($f): string {
    $q = array_filter(array_merge(['status' => $f['status'], 'type' => $f['type'], 'q' => $f['q'],
                                   'p' => $f['p'] > 1 ? $f['p'] : '', 'id' => (int)($_GET['id'] ?? 0) ?: ''], $over),
                      static fn($v) => $v !== '' && $v !== null && $v !== 0);
    return BASE_URL . '/modules/showroom/index.php' . ($q ? '?' . http_build_query($q) : '');
};

// ── What can be done to an inquiry ───────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    verifyCsrf();
    $action = (string)$_POST['action'];
    $iqId   = (int)($_POST['inquiry_id'] ?? 0);
    $iq     = $iqId ? siqDetail($db, $iqId) : null;
    $json   = $action === 'log_wa_link';

    if (!$iq) {
        if ($json) { header('Content-Type: application/json'); echo json_encode(['ok' => false]); exit; }
        setFlash('danger', 'That inquiry no longer exists.');
        redirect($here(['id' => '']));
    }
    $back = $here(['id' => $iqId]);

    if ($action === 'confirm_viewing') {
        // Confirming promises a customer that somebody will be there and the
        // car will be ready, so it sits with the roles that were told about
        // the request in the first place.
        if (!showroomCanConfirmViewing()) {
            setFlash('danger', 'Only an administrator or customer relations can confirm a viewing.');
        } else {
            $r = showroomConfirmViewing($db, $iqId, trim((string)($_POST['confirmed_date'] ?? '')),
                                        trim((string)($_POST['confirmed_time'] ?? '')), (int)$me['id']);
            if (!$r['ok']) setFlash('danger', $r['error']);
            else setFlash($r['emailed'] ? 'success' : 'warning',
                     ($r['rescheduled'] ? 'Viewing rearranged for ' : 'Viewing confirmed for ') . $r['when'] . '. ' . e($r['email_note']));
        }
        redirect($back);
    }

    if (!$canAct) {
        if ($json) { header('Content-Type: application/json'); echo json_encode(['ok' => false]); exit; }
        setFlash('danger', 'Your account can read inquiries but not act on them.');
        redirect($back);
    }

    switch ($action) {
        case 'update_status':
            $status = array_key_exists($_POST['status'] ?? '', siqStatuses()) ? $_POST['status'] : 'new';
            $db->prepare("UPDATE showroom_inquiries SET status = ?, responded_by = ?, responded_at = NOW() WHERE id = ?")
               ->execute([$status, (int)$me['id'], $iqId]);
            setFlash('success', 'Marked ' . strtolower(siqStatuses()[$status][0]) . '.');
            break;

        case 'save_notes':
            $db->prepare("UPDATE showroom_inquiries SET notes = ?, responded_by = ?, responded_at = NOW() WHERE id = ?")
               ->execute([trim((string)($_POST['notes'] ?? '')), (int)$me['id'], $iqId]);
            setFlash('success', 'Notes saved.');
            break;

        case 'save_phone':
            $r = siqSavePhone($db, $iq, (string)($_POST['phone'] ?? ''));
            if ($r['ok']) {
                siqLeadNote($db, siqLiveLeadId($iq), 'Phone number recorded: ' . $r['phone']);
                setFlash('success', 'Phone number saved: ' . e($r['phone']) . '.');
            } else {
                setFlash('danger', e($r['error']));
            }
            break;

        case 'reply_email':
            $to      = trim((string)$iq['inquiry_email']);
            $subject = trim((string)($_POST['subject'] ?? ''));
            $body    = trim((string)($_POST['body'] ?? ''));
            if ($to === '')                     { setFlash('danger', 'This inquiry has no e-mail address.'); break; }
            if ($subject === '' || $body === '') { setFlash('danger', 'Write a subject and a message first.'); break; }
            require_once __DIR__ . '/../../includes/mailer.php';
            $r  = sendMail($to, (string)$iq['inquiry_name'], $subject, siqEmailHtml($db, $iq, $subject, $body), 'showroom_inquiry', $iqId);
            $ok = !empty($r['ok']);
            siqLogReply($db, $iqId, 'email', $subject, $body, $ok, $ok ? '' : (string)($r['error'] ?? 'not sent'));
            if ($ok) {
                siqMarkContacted($db, $iqId);
                siqLeadNote($db, siqLiveLeadId($iq), 'E-mailed about the website inquiry: ' . $subject);
                setFlash('success', 'E-mail sent to ' . e($to) . '.');
            } else {
                setFlash('danger', 'The e-mail did not go: ' . e((string)($r['error'] ?? 'unknown error')));
            }
            break;

        case 'reply_whatsapp':
            $text = trim((string)($_POST['body'] ?? ''));
            if (trim((string)$iq['inquiry_phone']) === '') { setFlash('danger', 'Add the client\'s phone number first.'); break; }
            if ($text === '') { setFlash('danger', 'Write the message first.'); break; }
            require_once __DIR__ . '/../../includes/whatsapp.php';
            $r  = sendWhatsApp((string)$iq['inquiry_phone'], $text, 'showroom_inquiry', $iqId);
            $ok = !empty($r['ok']);
            siqLogReply($db, $iqId, 'whatsapp', null, $text, $ok, $ok ? '' : (string)($r['error'] ?? 'not sent'));
            if ($ok) {
                siqMarkContacted($db, $iqId);
                siqLeadNote($db, siqLiveLeadId($iq), 'WhatsApp sent about the website inquiry: ' . $text);
                setFlash('success', 'WhatsApp sent to ' . e((string)$iq['inquiry_phone']) . '.');
            } else {
                setFlash('danger', 'WhatsApp did not go: ' . e((string)($r['error'] ?? 'unknown error'))
                    . ' You can still use “Open in WhatsApp” to send it from this device.');
            }
            break;

        case 'log_wa_link':
            // The message goes from this device's WhatsApp, which the system
            // cannot see; what it can record is that it was opened to send.
            $text = trim((string)($_POST['body'] ?? ''));
            siqLogReply($db, $iqId, 'wa_link', null, $text, true);
            siqMarkContacted($db, $iqId);
            siqLeadNote($db, siqLiveLeadId($iq), 'WhatsApp opened to reply to the website inquiry.');
            header('Content-Type: application/json');
            echo json_encode(['ok' => true]);
            exit;

        case 'convert_lead':
            $r = siqConvert($db, $iq, [
                'name' => $_POST['name'] ?? '', 'phone' => $_POST['phone'] ?? '', 'email' => $_POST['email'] ?? '',
                'stage' => $_POST['stage'] ?? 'new', 'assigned_to' => $_POST['assigned_to'] ?? 0,
                'follow_up' => $_POST['follow_up'] ?? '',
            ]);
            if (!$r['ok']) { setFlash('danger', e($r['error'])); break; }
            setFlash('success', $r['linked']
                ? 'This client is already a lead' . ($r['owner'] !== '' ? ' with ' . e($r['owner']) : '') . ', so the inquiry has been linked to it.'
                : 'Lead created' . ($r['owner_id'] && $r['owner_id'] !== (int)$me['id'] ? ' and assigned.' : '.'));
            break;

        case 'assign_lead':
            $r = siqAssign($db, $iq, (int)($_POST['assigned_to'] ?? 0));
            setFlash($r['ok'] ? 'success' : 'danger', $r['ok'] ? 'Lead assigned to ' . e($r['who']) . '.' : e($r['error']));
            break;
    }
    redirect($back);
}

// ── What the page shows ──────────────────────────────────────────────────────
$S      = siqStats($db);
$L      = siqList($db, $f);
$viewId = (int)($_GET['id'] ?? 0);
$D      = $viewId ? siqDetail($db, $viewId) : null;
$R      = $D ? siqReplies($db, $viewId) : [];
$T      = $D ? siqTemplates($D, $me) : null;
$agents = $D && $canAct ? siqAgents($db) : [];
$today  = (string)$db->query("SELECT CURDATE()")->fetchColumn();
$tomorrow = (string)$db->query("SELECT DATE_ADD(CURDATE(), INTERVAL 1 DAY)")->fetchColumn();

require_once __DIR__ . '/../../includes/whatsapp.php';
$waLive  = function_exists('waConfigured') && waConfigured();
require_once __DIR__ . '/../../includes/sms.php';

$initials = static function (string $n): string {
    $o = '';
    foreach (array_slice(preg_split('/\s+/u', trim($n), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 2) as $w) $o .= mb_strtoupper(mb_substr($w, 0, 1));
    return $o !== '' ? $o : '?';
};
$photoUrl = static fn(?string $p): string => $p ? BASE_URL . '/uploads/cars/' . rawurlencode($p) : '';
$statusChip = static function (string $s): string {
    [$lbl, $tone] = siqStatuses()[$s] ?? [ucfirst($s), 'slate'];
    return '<span class="iq-chip t-' . $tone . '"><i class="dot"></i>' . e($lbl) . '</span>';
};
$stageLbl = static fn(?string $s): string => $s ? ucwords(str_replace('_', ' ', $s)) : '';

$pageStyles = ['inquiries.css'];
include __DIR__ . '/../../includes/header.php';
?>

<div class="iq<?= $D ? ' has-detail' : '' ?>" id="iq">

<!-- ── Title ──────────────────────────────────────────────────────────── -->
<header class="iq-head">
    <div class="iq-title">
        <span class="iq-title-ico"><i class="fa fa-inbox"></i></span>
        <div>
            <h1>Website Inquiries <?php if ($S['new']): ?><span class="iq-new-n"><?= $S['new'] ?> new</span><?php endif; ?></h1>
            <p>Questions and viewing requests from the website. Answer them, collect the number, and move them into the CRM.</p>
        </div>
    </div>
    <div class="iq-head-acts">
        <a href="<?= BASE_URL ?>/modules/showroom/messages.php" class="iq-btn"><i class="fa fa-envelope"></i>Contact messages</a>
        <a href="<?= BASE_URL ?>/showroom/" target="_blank" rel="noopener" class="iq-btn"><i class="fa fa-arrow-up-right-from-square"></i>View website</a>
    </div>
</header>

<!-- ── The figures ─────────────────────────────────────────────────────── -->
<section class="iq-stats">
    <a class="iq-stat t-coral" href="<?= e($here(['status' => 'new', 'p' => '', 'id' => ''])) ?>">
        <span class="ic"><i class="fa fa-bell"></i></span>
        <div><b><?= number_format($S['new']) ?></b><span>Waiting for an answer</span></div>
    </a>
    <a class="iq-stat t-amber" href="<?= e($here(['type' => 'viewing', 'status' => '', 'p' => '', 'id' => ''])) ?>">
        <span class="ic"><i class="fa fa-calendar-check"></i></span>
        <div><b><?= number_format($S['toConfirm']) ?></b><span>Viewings to confirm</span></div>
    </a>
    <div class="iq-stat t-sapphire">
        <span class="ic"><i class="fa fa-chart-line"></i></span>
        <div><b><?= number_format($S['week']) ?></b><span>In the last 7 days</span></div>
    </div>
    <div class="iq-stat t-violet" title="<?= $S['leads'] ?> of <?= $S['total'] ?> inquiries are CRM leads">
        <span class="ic"><i class="fa fa-user-plus"></i></span>
        <div><b><?= $S['total'] ? round($S['leads'] / $S['total'] * 100) : 0 ?>%</b><span>In the CRM as leads</span></div>
    </div>
    <div class="iq-stat t-emerald" title="From the inquiry arriving to the first answer sent from this page, last 90 days">
        <span class="ic"><i class="fa fa-stopwatch"></i></span>
        <div><b><?= e(siqDuration($S['avgReply'])) ?></b><span>Average first reply</span></div>
    </div>
</section>

<!-- ── Filters ─────────────────────────────────────────────────────────── -->
<div class="iq-bar">
    <nav class="iq-tabs" aria-label="Status">
        <?php $all = array_sum(array_map('intval', $S['byStatus'])); ?>
        <a class="iq-tab t-brand<?= $f['status'] === '' ? ' on' : '' ?>" href="<?= e($here(['status' => '', 'p' => '', 'id' => ''])) ?>">All<b><?= $all ?></b></a>
        <?php foreach (siqStatuses() as $k => [$lbl, $tone]): ?>
        <a class="iq-tab t-<?= $tone ?><?= $f['status'] === $k ? ' on' : '' ?>" href="<?= e($here(['status' => $k, 'p' => '', 'id' => ''])) ?>">
            <i class="dot"></i><?= e($lbl) ?><b><?= (int)($S['byStatus'][$k] ?? 0) ?></b>
        </a>
        <?php endforeach; ?>
    </nav>
    <div class="iq-seg" role="group" aria-label="Kind">
        <a class="<?= $f['type'] === '' ? 'on' : '' ?>" href="<?= e($here(['type' => '', 'p' => '', 'id' => ''])) ?>">Everything</a>
        <a class="<?= $f['type'] === 'enquiry' ? 'on' : '' ?>" href="<?= e($here(['type' => 'enquiry', 'p' => '', 'id' => ''])) ?>"><i class="fa fa-comment-dots"></i>Enquiries</a>
        <a class="<?= $f['type'] === 'viewing' ? 'on' : '' ?>" href="<?= e($here(['type' => 'viewing', 'p' => '', 'id' => ''])) ?>"><i class="fa fa-calendar-check"></i>Viewings</a>
    </div>
    <form class="iq-search" method="GET" role="search">
        <?php if ($f['status'] !== ''): ?><input type="hidden" name="status" value="<?= e($f['status']) ?>"><?php endif; ?>
        <?php if ($f['type'] !== ''): ?><input type="hidden" name="type" value="<?= e($f['type']) ?>"><?php endif; ?>
        <i class="fa fa-magnifying-glass"></i>
        <input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Name, phone, e-mail, car…" aria-label="Search inquiries">
    </form>
</div>

<div class="iq-panes">

<!-- ── The inbox ───────────────────────────────────────────────────────── -->
<aside class="iq-list" aria-label="Inquiries">
    <?php if (!$L['rows']): ?>
    <div class="iq-empty">
        <span class="ic"><i class="fa fa-inbox"></i></span>
        <h3><?= $f['q'] !== '' || $f['status'] !== '' || $f['type'] !== '' ? 'Nothing matches' : 'No inquiries yet' ?></h3>
        <p><?= $f['q'] !== '' || $f['status'] !== '' || $f['type'] !== ''
                ? 'Try another tab or clear the search.'
                : 'When a visitor asks about a car on the website, it lands here.' ?></p>
    </div>
    <?php endif; ?>

    <?php foreach ($L['rows'] as $i => $r):
        $rid   = (int)$r['id'];
        $isV   = ($r['request_type'] ?? '') === 'viewing';
        $car   = siqCarLabel($r);
        $tint  = $rid % 6;
        $isNew = $r['status'] === 'new';
    ?>
    <a class="iq-item<?= $viewId === $rid ? ' on' : '' ?><?= $isNew ? ' is-new' : '' ?>" style="--i:<?= $i ?>"
       href="<?= e($here(['id' => $rid])) ?>">
        <span class="iq-av av<?= $tint ?>"><?= e($initials((string)$r['inquiry_name'])) ?></span>
        <div class="iq-item-b">
            <div class="iq-item-top">
                <b><?= e($r['inquiry_name']) ?></b>
                <time><?= e(siqAgo($r['mins'] !== null ? (int)$r['mins'] : null, (string)$r['created_at'])) ?></time>
            </div>
            <div class="iq-item-car">
                <?php if ($r['photo']): ?><img src="<?= e($photoUrl($r['photo'])) ?>" alt="" loading="lazy"><?php else: ?><i class="fa fa-car-side"></i><?php endif; ?>
                <span><?= e($car ?: 'Car no longer listed') ?></span>
            </div>
            <?php if (trim((string)$r['message']) !== ''): ?>
            <p class="iq-item-msg"><?= e(mb_strimwidth(preg_replace('/\s+/', ' ', (string)$r['message']), 0, 110, '…')) ?></p>
            <?php endif; ?>
            <div class="iq-item-tags">
                <?= $statusChip((string)$r['status']) ?>
                <?php if ($isV): ?>
                <span class="iq-chip t-amber"><i class="fa fa-calendar-check"></i>Viewing<?= !empty($r['preferred_date']) ? ' · ' . e(date('j M', strtotime((string)$r['preferred_date']))) : '' ?></span>
                <?php endif; ?>
                <?php if (!empty($r['lead_exists'])): ?>
                <span class="iq-chip t-violet" title="CRM lead<?= $r['lead_owner'] ? ' · ' . e($r['lead_owner']) : ' · not assigned' ?>"><i class="fa fa-user-check"></i><?= $r['lead_owner'] ? e(strtok((string)$r['lead_owner'], ' ')) : 'Lead' ?></span>
                <?php endif; ?>
                <?php if (trim((string)$r['inquiry_phone']) === ''): ?>
                <span class="iq-chip t-coral" title="No phone number yet"><i class="fa fa-phone-slash"></i>No number</span>
                <?php endif; ?>
                <?php if ((int)$r['replies'] > 0): ?>
                <span class="iq-chip t-emerald" title="<?= (int)$r['replies'] ?> answer(s) sent from here">
                    <i class="<?= $r['last_channel'] === 'email' ? 'fa fa-envelope' : 'fab fa-whatsapp' ?>"></i><?= (int)$r['replies'] ?>
                </span>
                <?php endif; ?>
            </div>
        </div>
    </a>
    <?php endforeach; ?>

    <?php if ($L['pages'] > 1): ?>
    <nav class="iq-pager">
        <?php if ($L['page'] > 1): ?><a href="<?= e($here(['p' => $L['page'] - 1, 'id' => ''])) ?>"><i class="fa fa-chevron-left"></i></a><?php endif; ?>
        <span>Page <?= $L['page'] ?> of <?= $L['pages'] ?> · <?= number_format($L['total']) ?> inquiries</span>
        <?php if ($L['page'] < $L['pages']): ?><a href="<?= e($here(['p' => $L['page'] + 1, 'id' => ''])) ?>"><i class="fa fa-chevron-right"></i></a><?php endif; ?>
    </nav>
    <?php endif; ?>
</aside>

<!-- ── The open inquiry ────────────────────────────────────────────────── -->
<main class="iq-detail" id="iqDetail">
<?php if (!$D): ?>
    <div class="iq-pick">
        <span class="ic"><i class="fa fa-hand-pointer"></i></span>
        <h3>Open an inquiry</h3>
        <p>Pick one on the left to read it, reply by WhatsApp or e-mail, and move it into the CRM.</p>
    </div>
<?php else:
    $id      = (int)$D['id'];
    $isV     = ($D['request_type'] ?? '') === 'viewing';
    $car     = siqCarLabel($D);
    $phone   = trim((string)$D['inquiry_phone']);
    $email   = trim((string)$D['inquiry_email']);
    $digits  = $phone !== '' ? smsNormalizePhone($phone) : '';
    $leadId  = siqLiveLeadId($D);
    $isMine  = $leadId && (int)($D['lead_owner_id'] ?? 0) === (int)$me['id'];
    $canOpen = $leadId && (authRole() !== 'customer_relations' || $isMine);
    $ask     = (float)($D['asking_price'] ?? 0);
    $offer   = !empty($D['on_offer']) ? (float)($D['offer_price'] ?? 0) : 0;
?>
    <a class="iq-back" href="<?= e($here(['id' => ''])) ?>"><i class="fa fa-arrow-left"></i>All inquiries</a>

    <!-- Who -->
    <section class="iq-hero <?= $isV ? 't-amber' : 't-brand' ?>">
        <span class="iq-av av<?= $id % 6 ?> lg"><?= e($initials((string)$D['inquiry_name'])) ?></span>
        <div class="iq-hero-b">
            <div class="iq-hero-kind"><i class="fa <?= $isV ? 'fa-calendar-check' : 'fa-comment-dots' ?>"></i><?= $isV ? 'Viewing request' : 'Website enquiry' ?> · #<?= $id ?></div>
            <h2><?= e($D['inquiry_name']) ?></h2>
            <div class="iq-hero-meta">
                <?= $statusChip((string)$D['status']) ?>
                <span><i class="fa-regular fa-clock"></i><?= e(date('D j M Y, g:ia', strtotime((string)$D['created_at']))) ?> · <?= e(siqAgo($D['mins'] !== null ? (int)$D['mins'] : null, (string)$D['created_at'])) ?></span>
            </div>
        </div>
        <div class="iq-hero-acts">
            <?php if ($phone !== ''): ?>
            <a class="iq-act call" href="tel:<?= e(preg_replace('/[^\d+]/', '', $phone)) ?>" title="Call <?= e($phone) ?>"><i class="fa fa-phone"></i><span><?= e($phone) ?></span></a>
            <?php endif; ?>
            <?php if ($email !== ''): ?>
            <a class="iq-act mail" href="#iqReply" data-tab="email" title="E-mail <?= e($email) ?>"><i class="fa fa-envelope"></i><span><?= e($email) ?></span></a>
            <?php endif; ?>
        </div>
    </section>

    <?php /* No number: the first thing to fix, so it comes first. */ ?>
    <?php if ($phone === ''): ?>
    <section class="iq-card iq-nophone">
        <div class="iq-nophone-h"><i class="fa fa-phone-slash"></i><div><b>No phone number on this inquiry</b>
            <span>Ask for it by e-mail, then record it here so the client can be called and messaged on WhatsApp.</span></div></div>
        <?php if ($canAct): ?>
        <form method="POST" class="iq-inline">
            <?= csrfField() ?><input type="hidden" name="action" value="save_phone"><input type="hidden" name="inquiry_id" value="<?= $id ?>">
            <input type="tel" name="phone" class="form-control" placeholder="e.g. 0712 345 678" required aria-label="Client phone number">
            <button class="iq-btn primary"><i class="fa fa-floppy-disk"></i>Save number</button>
        </form>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <div class="iq-grid">
        <!-- The car -->
        <section class="iq-card iq-car">
            <div class="iq-car-ph">
                <?php if ($D['photo']): ?><img src="<?= e($photoUrl($D['photo'])) ?>" alt=""><?php else: ?><i class="fa fa-car-side"></i><?php endif; ?>
            </div>
            <div class="iq-car-b">
                <span class="iq-k">Car of interest</span>
                <b><?= e($car ?: 'No longer listed') ?></b>
                <?php if ($offer > 0): ?>
                <div class="iq-price"><span class="was">KES <?= number_format($ask) ?></span> KES <?= number_format($offer) ?> <em>On offer</em></div>
                <?php elseif ($ask > 0): ?>
                <div class="iq-price">KES <?= number_format($ask) ?></div>
                <?php endif; ?>
                <div class="iq-car-meta">
                    <?php if (!empty($D['registration_number'])): ?><span class="plate"><?= e(strtoupper((string)$D['registration_number'])) ?></span><?php endif; ?>
                    <?php if (!empty($D['car_location'])): ?><span><i class="fa fa-location-dot"></i><?= e($D['car_location']) ?></span><?php endif; ?>
                </div>
                <?php if (!empty($D['car_id']) && $car !== ''): ?>
                <div class="iq-car-links">
                    <a href="<?= e(carUrl($db, (int)$D['car_id'])) ?>" target="_blank" rel="noopener"><i class="fa fa-globe"></i>On the website</a>
                    <a href="<?= BASE_URL ?>/modules/cars/view.php?id=<?= (int)$D['car_id'] ?>"><i class="fa fa-car"></i>Car record</a>
                </div>
                <?php endif; ?>
            </div>
        </section>

        <!-- What they said -->
        <section class="iq-card iq-said">
            <span class="iq-k">They said</span>
            <?php if (trim((string)$D['message']) !== ''): ?>
            <div class="iq-bubble"><?= nl2br(e((string)$D['message'])) ?></div>
            <?php else: ?>
            <div class="iq-muted">No message, just their details.</div>
            <?php endif; ?>
            <?php if ($isV): ?>
            <div class="iq-wants">
                <i class="fa fa-calendar-day"></i>
                <div><b>Wants to come <?= !empty($D['preferred_date']) ? e(date('l j M', strtotime((string)$D['preferred_date']))) : '(no day given)' ?></b>
                    <span><?= e(showroomViewingSlotLabel($D['preferred_time'] ?? null) ?: 'Any time') ?><?= !empty($D['location_name']) ? ' · ' . e($D['location_name']) : '' ?></span></div>
            </div>
            <?php endif; ?>
        </section>
    </div>

    <?php /* ── Confirm the viewing ─────────────────────────────────────────
             A date and a clock time, not the slot the customer asked for: the
             point of confirming is to replace a preference with an appointment
             they can turn up to. Re-saving rearranges it and sends another. */ ?>
    <?php if ($isV): $isConfirmed = !empty($D['confirmed_at']); ?>
    <section class="iq-card iq-confirm <?= $isConfirmed ? 'done' : '' ?>">
        <div class="iq-card-h">
            <span class="iq-card-ico <?= $isConfirmed ? 't-emerald' : 't-amber' ?>"><i class="fa <?= $isConfirmed ? 'fa-circle-check' : 'fa-calendar-check' ?>"></i></span>
            <div>
                <b><?php if ($isConfirmed): ?>Confirmed for <?= e(date('l j F Y', strtotime((string)$D['confirmed_date']))) ?> at <?= e(date('g:ia', strtotime($D['confirmed_date'] . ' ' . $D['confirmed_time']))) ?><?php else: ?>Confirm this viewing<?php endif; ?></b>
                <span><?php if ($isConfirmed): ?><?= !empty($D['confirmed_by_name']) ? 'by ' . e($D['confirmed_by_name']) : '' ?><?= $email === '' ? ' · no e-mail on file, so nothing was sent' : '' ?>
                      <?php elseif ($email !== ''): ?>Saving e-mails <?= e($email) ?> the day, the time and how to find us.
                      <?php else: ?>No e-mail address, so please call them. The appointment is still recorded.<?php endif; ?></span>
            </div>
        </div>
        <?php if (showroomCanConfirmViewing()): ?>
        <form method="POST" class="iq-inline">
            <?= csrfField() ?><input type="hidden" name="inquiry_id" value="<?= $id ?>"><input type="hidden" name="action" value="confirm_viewing">
            <input type="date" name="confirmed_date" class="form-control" required min="<?= e($today) ?>" aria-label="Date"
                   value="<?= e((string)($D['confirmed_date'] ?: ($D['preferred_date'] ?: $today))) ?>">
            <input type="time" name="confirmed_time" class="form-control" required aria-label="Time"
                   value="<?= e($D['confirmed_time'] ? substr((string)$D['confirmed_time'], 0, 5) : showroomViewingSlotStart($D['preferred_time'] ?? null)) ?>">
            <button class="iq-btn <?= $isConfirmed ? '' : 'emerald' ?>"><i class="fa fa-paper-plane"></i><?= $isConfirmed ? 'Rearrange & resend' : 'Confirm & e-mail client' ?></button>
        </form>
        <?php endif; ?>
    </section>
    <?php endif; ?>

    <!-- ── Reply ──────────────────────────────────────────────────────── -->
    <section class="iq-card iq-reply" id="iqReply">
        <div class="iq-card-h">
            <span class="iq-card-ico t-brand"><i class="fa fa-reply"></i></span>
            <div><b>Reply</b><span>Start from a ready answer and make it yours. Every reply is kept below.</span></div>
        </div>
        <div class="iq-rtabs" role="tablist">
            <button type="button" class="on wa" data-pane="wa" role="tab"><i class="fab fa-whatsapp"></i>WhatsApp</button>
            <button type="button" class="em" data-pane="email" role="tab"><i class="fa fa-envelope"></i>E-mail</button>
        </div>

        <div class="iq-rpane on" data-pane="wa">
            <?php if ($phone === ''): ?>
            <div class="iq-muted"><i class="fa fa-circle-info"></i> Add the client's phone number above to message them on WhatsApp.</div>
            <?php else: ?>
            <div class="iq-quick">
                <?php foreach ($T['wa'] as $k => [$lbl, $text]): ?>
                <button type="button" data-fill-wa="<?= e($text) ?>"><?= e($lbl) ?></button>
                <?php endforeach; ?>
            </div>
            <form method="POST" id="iqWaForm">
                <?= csrfField() ?><input type="hidden" name="action" value="reply_whatsapp"><input type="hidden" name="inquiry_id" value="<?= $id ?>">
                <textarea name="body" id="iqWaText" class="form-control" rows="5" maxlength="1500" required><?= e($T['wa']['thanks'][1]) ?></textarea>
                <div class="iq-rfoot">
                    <span class="iq-to"><i class="fab fa-whatsapp"></i>To <?= e($phone) ?></span>
                    <?php if ($canAct): ?>
                    <button type="button" class="iq-btn" id="iqWaOpen" data-digits="<?= e($digits) ?>" title="Opens WhatsApp on this device with the message ready">
                        <i class="fa fa-arrow-up-right-from-square"></i>Open in WhatsApp</button>
                    <?php if ($waLive): ?>
                    <button class="iq-btn wa"><i class="fab fa-whatsapp"></i>Send from company WhatsApp</button>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
            </form>
            <?php endif; ?>
        </div>

        <div class="iq-rpane" data-pane="email">
            <?php if ($email === ''): ?>
            <div class="iq-muted"><i class="fa fa-circle-info"></i> This inquiry has no e-mail address. Reply on WhatsApp or call instead.</div>
            <?php else: ?>
            <div class="iq-quick">
                <?php foreach ($T['email'] as $k => [$lbl, $subj, $text]): ?>
                <button type="button" data-fill-subject="<?= e($subj) ?>" data-fill-body="<?= e($text) ?>"><?= e($lbl) ?></button>
                <?php endforeach; ?>
            </div>
            <form method="POST">
                <?= csrfField() ?><input type="hidden" name="action" value="reply_email"><input type="hidden" name="inquiry_id" value="<?= $id ?>">
                <input type="text" name="subject" id="iqEmSubject" class="form-control mb-2" maxlength="200" required value="<?= e($T['email']['thanks'][1]) ?>" aria-label="Subject">
                <textarea name="body" id="iqEmBody" class="form-control" rows="8" required><?= e($T['email']['thanks'][2]) ?></textarea>
                <div class="iq-rfoot">
                    <span class="iq-to"><i class="fa fa-envelope"></i>To <?= e($email) ?></span>
                    <?php if ($canAct): ?>
                    <button class="iq-btn primary"><i class="fa fa-paper-plane"></i>Send e-mail</button>
                    <?php endif; ?>
                </div>
            </form>
            <?php endif; ?>
        </div>
    </section>

    <div class="iq-grid">
        <!-- ── The lead ───────────────────────────────────────────────── -->
        <section class="iq-card iq-lead">
            <div class="iq-card-h">
                <span class="iq-card-ico t-violet"><i class="fa fa-user-plus"></i></span>
                <div><b>In the CRM</b><span><?= $leadId ? 'This inquiry is a lead.' : 'Not a lead yet.' ?></span></div>
            </div>
            <?php if ($leadId): ?>
            <div class="iq-leadbox">
                <div><span class="iq-k">Lead</span><b><?= e($D['lead_name'] ?: $D['inquiry_name']) ?></b></div>
                <div><span class="iq-k">Stage</span><b><?= e($stageLbl($D['lead_stage'])) ?></b></div>
                <div><span class="iq-k">With</span><b><?= $D['lead_owner'] ? e($D['lead_owner']) : '<em class="iq-warn">Nobody yet</em>' ?></b></div>
            </div>
            <div class="iq-inline">
                <?php if ($canOpen): ?>
                <a class="iq-btn violet" href="<?= BASE_URL ?>/modules/crm/view_lead.php?id=<?= $leadId ?>"><i class="fa fa-arrow-up-right-from-square"></i>Open the lead</a>
                <?php endif; ?>
                <?php if ($canAct && siqCanAssign()): ?>
                <form method="POST" class="iq-inline">
                    <?= csrfField() ?><input type="hidden" name="action" value="assign_lead"><input type="hidden" name="inquiry_id" value="<?= $id ?>">
                    <select name="assigned_to" class="form-select" required aria-label="Assign to">
                        <option value="">Assign to…</option>
                        <?php foreach ($agents as $a): ?>
                        <option value="<?= (int)$a['id'] ?>" <?= (int)$a['id'] === (int)($D['lead_owner_id'] ?? 0) ? 'selected' : '' ?>><?= e($a['name']) ?><?= $a['role'] === 'customer_relations' ? ' · CR' : '' ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button class="iq-btn"><i class="fa fa-user-tag"></i>Assign</button>
                </form>
                <?php elseif ($canAct && empty($D['lead_owner_id'])): ?>
                <form method="POST">
                    <?= csrfField() ?><input type="hidden" name="action" value="assign_lead"><input type="hidden" name="inquiry_id" value="<?= $id ?>">
                    <input type="hidden" name="assigned_to" value="<?= (int)$me['id'] ?>">
                    <button class="iq-btn violet"><i class="fa fa-hand"></i>Take this lead</button>
                </form>
                <?php endif; ?>
            </div>
            <?php elseif ($canAct): ?>
            <form method="POST" class="iq-convert">
                <?= csrfField() ?><input type="hidden" name="action" value="convert_lead"><input type="hidden" name="inquiry_id" value="<?= $id ?>">
                <label>Name<input type="text" name="name" class="form-control" required value="<?= e($D['inquiry_name']) ?>"></label>
                <label>Phone<input type="tel" name="phone" class="form-control" value="<?= e($phone) ?>" placeholder="0712 345 678"<?= $email === '' ? ' required' : '' ?>></label>
                <label>E-mail<input type="email" name="email" class="form-control" value="<?= e($email) ?>"></label>
                <label>Stage
                    <select name="stage" class="form-select">
                        <option value="new">New</option><option value="hot">Hot</option>
                        <option value="lukewarm">Lukewarm</option><option value="cold">Cold</option>
                    </select>
                </label>
                <?php if (siqCanAssign()): ?>
                <label>Assign to
                    <select name="assigned_to" class="form-select">
                        <option value="">Nobody yet</option>
                        <?php foreach ($agents as $a): ?><option value="<?= (int)$a['id'] ?>"><?= e($a['name']) ?><?= $a['role'] === 'customer_relations' ? ' · CR' : '' ?></option><?php endforeach; ?>
                    </select>
                </label>
                <?php else: ?>
                <label>Assign to<input type="text" class="form-control" value="You" disabled></label>
                <?php endif; ?>
                <label>Follow up on<input type="date" name="follow_up" class="form-control" value="<?= e($tomorrow) ?>" min="<?= e($today) ?>"></label>
                <div class="iq-convert-foot">
                    <span>If this client is already in the CRM, the inquiry is linked to that lead instead.</span>
                    <button class="iq-btn violet"><i class="fa fa-user-plus"></i>Convert to lead</button>
                </div>
            </form>
            <?php endif; ?>
        </section>

        <!-- ── Status and notes ───────────────────────────────────────── -->
        <section class="iq-card iq-status">
            <div class="iq-card-h">
                <span class="iq-card-ico t-slate"><i class="fa fa-list-check"></i></span>
                <div><b>Status &amp; notes</b><span><?= $D['responded_by_name'] ? 'Last updated by ' . e($D['responded_by_name']) : 'Only the team sees these notes.' ?></span></div>
            </div>
            <?php if ($canAct): ?>
            <form method="POST" class="iq-statuses">
                <?= csrfField() ?><input type="hidden" name="action" value="update_status"><input type="hidden" name="inquiry_id" value="<?= $id ?>">
                <?php foreach (siqStatuses() as $k => [$lbl, $tone]): ?>
                <button name="status" value="<?= $k ?>" class="t-<?= $tone ?><?= $D['status'] === $k ? ' on' : '' ?>"><i class="dot"></i><?= e($lbl) ?></button>
                <?php endforeach; ?>
            </form>
            <form method="POST">
                <?= csrfField() ?><input type="hidden" name="action" value="save_notes"><input type="hidden" name="inquiry_id" value="<?= $id ?>">
                <textarea name="notes" class="form-control" rows="3" placeholder="e.g. Spoke to her on Tuesday; comparing finance offers, call back Friday."><?= e($D['notes'] ?? '') ?></textarea>
                <div class="iq-rfoot"><span></span><button class="iq-btn"><i class="fa fa-floppy-disk"></i>Save notes</button></div>
            </form>
            <?php if ($phone !== ''): ?>
            <details class="iq-editphone">
                <summary><i class="fa fa-phone"></i>Change the phone number</summary>
                <form method="POST" class="iq-inline">
                    <?= csrfField() ?><input type="hidden" name="action" value="save_phone"><input type="hidden" name="inquiry_id" value="<?= $id ?>">
                    <input type="tel" name="phone" class="form-control" value="<?= e($phone) ?>" required aria-label="Client phone number">
                    <button class="iq-btn"><i class="fa fa-floppy-disk"></i>Save</button>
                </form>
            </details>
            <?php endif; ?>
            <?php else: ?>
            <div class="iq-muted"><?= $D['notes'] ? nl2br(e((string)$D['notes'])) : 'No notes.' ?></div>
            <?php endif; ?>
        </section>
    </div>

    <!-- ── History ────────────────────────────────────────────────────── -->
    <section class="iq-card iq-history">
        <div class="iq-card-h">
            <span class="iq-card-ico t-sapphire"><i class="fa fa-clock-rotate-left"></i></span>
            <div><b>History</b><span>What was sent from this page, newest first.</span></div>
        </div>
        <ol class="iq-tl">
            <?php foreach ($R as $h):
                [$ico, $cls, $lbl] = match ($h['channel']) {
                    'email'    => ['fa fa-envelope', 'em', 'E-mail'],
                    'whatsapp' => ['fab fa-whatsapp', 'wa', 'WhatsApp'],
                    'wa_link'  => ['fab fa-whatsapp', 'wa', 'WhatsApp, from a phone'],
                    default    => ['fa fa-note-sticky', 'nt', ucfirst((string)$h['channel'])],
                }; ?>
            <li class="<?= $cls ?><?= $h['ok'] ? '' : ' failed' ?>">
                <span class="tl-ico"><i class="<?= $ico ?>"></i></span>
                <div class="tl-b">
                    <div class="tl-h"><b><?= e($lbl) ?><?= $h['ok'] ? '' : ' · not sent' ?></b>
                        <span><?= e($h['user_name'] ?: 'System') ?> · <?= e(date('j M Y, g:ia', strtotime((string)$h['created_at']))) ?></span></div>
                    <?php if (!empty($h['subject'])): ?><div class="tl-subj"><?= e($h['subject']) ?></div><?php endif; ?>
                    <?php if (!empty($h['body'])): ?><div class="tl-body"><?= nl2br(e(mb_strimwidth((string)$h['body'], 0, 600, '…'))) ?></div><?php endif; ?>
                    <?php if (!$h['ok'] && !empty($h['error'])): ?><div class="tl-err"><?= e($h['error']) ?></div><?php endif; ?>
                </div>
            </li>
            <?php endforeach; ?>
            <li class="in">
                <span class="tl-ico"><i class="fa fa-globe"></i></span>
                <div class="tl-b"><div class="tl-h"><b><?= $isV ? 'Viewing requested' : 'Enquiry received' ?> on the website</b>
                    <span><?= e(date('j M Y, g:ia', strtotime((string)$D['created_at']))) ?></span></div></div>
            </li>
        </ol>
    </section>
<?php endif; ?>
</main>
</div><!-- /.iq-panes -->
</div><!-- /.iq -->

<?php
ob_start();
?>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var root = document.getElementById('iq');
    if (!root) return;

    // The search box submits as you stop typing.
    var s = root.querySelector('.iq-search input');
    if (s) { var t; s.addEventListener('input', function () { clearTimeout(t); t = setTimeout(function () { s.form.submit(); }, 600); }); }

    // WhatsApp / e-mail tabs.
    function showPane(name) {
        root.querySelectorAll('.iq-rtabs button').forEach(function (b) { b.classList.toggle('on', b.dataset.pane === name); });
        root.querySelectorAll('.iq-rpane').forEach(function (p) { p.classList.toggle('on', p.dataset.pane === name); });
    }
    root.querySelectorAll('.iq-rtabs button').forEach(function (b) { b.addEventListener('click', function () { showPane(b.dataset.pane); }); });
    root.querySelectorAll('[data-tab]').forEach(function (a) { a.addEventListener('click', function () { showPane(a.dataset.tab); }); });

    // Ready-made answers fill the boxes.
    root.addEventListener('click', function (e) {
        var b = e.target.closest('[data-fill-wa]');
        if (b) { var w = document.getElementById('iqWaText'); if (w) { w.value = b.dataset.fillWa; w.focus(); } return; }
        b = e.target.closest('[data-fill-body]');
        if (b) {
            var su = document.getElementById('iqEmSubject'), bo = document.getElementById('iqEmBody');
            if (su) su.value = b.dataset.fillSubject;
            if (bo) { bo.value = b.dataset.fillBody; bo.focus(); }
        }
    });

    // Open in WhatsApp on this device: recorded first, then opened.
    var open = document.getElementById('iqWaOpen');
    if (open) open.addEventListener('click', function () {
        var text = (document.getElementById('iqWaText') || {}).value || '';
        var url  = 'https://wa.me/' + open.dataset.digits + '?text=' + encodeURIComponent(text);
        // Not 'noopener' in the features: with it the browser hands back no
        // window, and the fallback below would take this page away instead.
        var win  = window.open(url, '_blank');
        if (win) win.opener = null;
        var fd   = new FormData();
        fd.append('action', 'log_wa_link');
        fd.append('inquiry_id', '<?= (int)($D['id'] ?? 0) ?>');
        fd.append('body', text);
        fetch(location.pathname, { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function () { setTimeout(function () { location.reload(); }, 400); })
            .catch(function () {});
        if (!win) location.href = url;
    });

    // Arrived from a notification: bring the inquiry into view on a phone.
    <?php if ($D): ?>
    if (window.matchMedia('(max-width: 991.98px)').matches) {
        var d = document.getElementById('iqDetail'); if (d) d.scrollIntoView({ block: 'start' });
    }
    <?php endif; ?>
});
</script>
<?php
$extraJs = ob_get_clean();
include __DIR__ . '/../../includes/footer.php';
