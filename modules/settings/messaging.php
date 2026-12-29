<?php
require_once __DIR__ . '/../../includes/functions.php';
requireLogin();
requireRole('admin');

// Loaded up here rather than beside their first use further down: the POST
// handlers run before that point, and one of them calls dispatchEvents().
require_once __DIR__ . '/../../includes/whatsapp.php';
require_once __DIR__ . '/../../includes/dispatch.php';

$pageTitle = 'Messaging & Alerts';
$db        = getDB();

// ── Table migrations ──────────────────────────────────────────────────────────
try { $db->exec("CREATE TABLE IF NOT EXISTS sms_log (
    id         INT AUTO_INCREMENT PRIMARY KEY,
    channel    VARCHAR(20) DEFAULT 'sms',
    phone      VARCHAR(30) NOT NULL,
    message    TEXT,
    ref_type   VARCHAR(50),
    ref_id     INT DEFAULT 0,
    status     VARCHAR(20) DEFAULT 'sent',
    response   TEXT,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ref (ref_type, ref_id),
    INDEX idx_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (\Throwable $_) {}

try {
    if (file_exists(__DIR__ . '/../../includes/mailer.php')) {
        require_once __DIR__ . '/../../includes/mailer.php';
        ensureEmailLogsTable($db);
    }
} catch (\Throwable $_) {}

// ── Defaults ──────────────────────────────────────────────────────────────────
$credKeys = [
    'at_api_key'          => '',
    'at_username'         => '',
    'at_sender_id'        => '',
    'shanfix_base_url'    => 'https://sms.shanfixtechnology.com',
    'shanfix_client_id'   => '',
    'shanfix_api_key'     => '',
    'shanfix_sender_id'   => '',
];
$ruleEvents = [
    'sale'         => 'Vehicle Sale Confirmed',
    'job_complete' => 'Workshop Job Completed',
    'payment'      => 'Payment Received',
    'booking'      => 'Service Booking Confirmed',
];
$smsWaChannels = ['sms', 'whatsapp'];
$emailDefaults = [
    'alert_email_sale'         => '0',
    'alert_email_job_complete' => '0',
    'alert_email_payment'      => '1',
    'alert_email_booking'      => '1',
];

$rows     = $db->query("SELECT setting_key, setting_value FROM settings")->fetchAll();
$settings = array_column($rows, 'setting_value', 'setting_key');

$stmt = $db->prepare("INSERT IGNORE INTO settings (setting_key, setting_value) VALUES (?,?)");
foreach ($credKeys as $k => $v) {
    if (!array_key_exists($k, $settings)) { $stmt->execute([$k, $v]); $settings[$k] = $v; }
}
foreach ($ruleEvents as $ev => $_) {
    foreach ($smsWaChannels as $ch) {
        $key = "alert_{$ch}_{$ev}";
        if (!array_key_exists($key, $settings)) { $stmt->execute([$key, '0']); $settings[$key] = '0'; }
    }
}
foreach ($emailDefaults as $k => $v) {
    if (!array_key_exists($k, $settings)) { $stmt->execute([$k, $v]); $settings[$k] = $v; }
}

$activeTab = $_GET['tab'] ?? 'credentials';

// The health check makes live calls to the provider, so it is its own page
// rather than a panel that would run on every visit to this one. It sits in the
// tab strip because that is where somebody looking for it will look.
if ($activeTab === 'health') redirect(BASE_URL . '/modules/settings/notify_check.php');

// ── POST: save credentials ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_credentials') {
    $uStmt = $db->prepare("INSERT INTO settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
    $updates = [
        'at_username'       => trim($_POST['at_username']       ?? ''),
        'at_sender_id'      => trim($_POST['at_sender_id']      ?? ''),
        'shanfix_base_url'  => rtrim(trim($_POST['shanfix_base_url'] ?? ''), '/'),
        'shanfix_client_id' => trim($_POST['shanfix_client_id'] ?? ''),
        'shanfix_sender_id' => trim($_POST['shanfix_sender_id'] ?? ''),
    ];
    // A blank key box means "leave it alone", not "erase it" — otherwise
    // saving the sender ID would wipe the credential every time.
    if (!empty($_POST['at_api_key']))      $updates['at_api_key']      = trim($_POST['at_api_key']);
    if (!empty($_POST['shanfix_api_key'])) $updates['shanfix_api_key'] = trim($_POST['shanfix_api_key']);
    if ($updates['shanfix_base_url'] === '') $updates['shanfix_base_url'] = 'https://sms.shanfixtechnology.com';
    foreach ($updates as $k => $v) { $uStmt->execute([$k, $v]); $settings[$k] = $v; }
    setFlash('success', 'API credentials saved.');
    redirect(BASE_URL . '/modules/settings/messaging.php?tab=credentials');
}

// ── POST: save alert rules ────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_rules') {
    $uStmt = $db->prepare("INSERT INTO settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
    foreach ($ruleEvents as $ev => $_) {
        foreach ($smsWaChannels as $ch) {
            $key = "alert_{$ch}_{$ev}";
            $val = isset($_POST[$key]) ? '1' : '0';
            $uStmt->execute([$key, $val]);
            $settings[$key] = $val;
        }
        $emailKey = "alert_email_{$ev}";
        $emailVal = isset($_POST[$emailKey]) ? '1' : '0';
        $uStmt->execute([$emailKey, $emailVal]);
        $settings[$emailKey] = $emailVal;
    }
    setFlash('success', 'Alert rules saved.');
    redirect(BASE_URL . '/modules/settings/messaging.php?tab=rules');
}

// ── POST: save the document & update notifications ────────────────────────────
// Written as explicit 1/0 for every box rather than only the ticked ones: an
// unticked checkbox sends nothing at all, so saving only what arrived would
// make switching something OFF impossible.
// ── POST: how quiet leads get chased ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_nudge') {
    $uStmt = $db->prepare("INSERT INTO settings (setting_key,setting_value) VALUES (?,?)
                           ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
    // Bounded on the way in. A follow-up window of zero days would message
    // everybody the moment they were entered, and a cap of zero would send
    // nothing while looking switched on.
    $updates = [
        'lead_nudge_enabled'  => isset($_POST['lead_nudge_enabled'])  ? '1' : '0',
        'lead_nudge_whatsapp' => isset($_POST['lead_nudge_whatsapp']) ? '1' : '0',
        'lead_nudge_email'    => isset($_POST['lead_nudge_email'])    ? '1' : '0',
        'lead_nudge_days'     => (string)max(1, min(180, (int)($_POST['lead_nudge_days']     ?? 14))),
        'lead_nudge_cooldown' => (string)max(1, min(365, (int)($_POST['lead_nudge_cooldown'] ?? 30))),
        'lead_nudge_cap'      => (string)max(1, min(500, (int)($_POST['lead_nudge_cap']      ?? 40))),
        'lead_nudge_message'  => trim((string)($_POST['lead_nudge_message'] ?? '')),
    ];
    foreach ($updates as $k => $v) { $uStmt->execute([$k, $v]); $settings[$k] = $v; }
    setFlash('success', 'Follow-up settings saved.');
    redirect(BASE_URL . '/modules/settings/messaging.php?tab=notify');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_notify') {
    verifyCsrf();
    $uStmt = $db->prepare("INSERT INTO settings (setting_key,setting_value) VALUES (?,?)
                           ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
    foreach (array_keys(dispatchEvents()) as $ev) {
        foreach (['client', 'email', 'whatsapp'] as $ch) {
            $key = "notify_{$ch}_{$ev}";
            $uStmt->execute([$key, isset($_POST[$key]) ? '1' : '0']);
            $settings[$key] = isset($_POST[$key]) ? '1' : '0';
        }
    }
    // Which other channels the customer's messages go on (includes/client_notify.php).
    foreach (['portal', 'email', 'sms'] as $ch) {
        $key = 'client_channel_' . $ch;
        $uStmt->execute([$key, isset($_POST[$key]) ? '1' : '0']);
        $settings[$key] = isset($_POST[$key]) ? '1' : '0';
    }
    setFlash('success', 'Notification settings saved.');
    redirect(BASE_URL . '/modules/settings/messaging.php?tab=notify');
}

// ── POST: automatic client reminders (modules/clients/_reminders.php) ──────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['action'] ?? '', ['save_client_auto', 'run_client_auto'], true)) {
    verifyCsrf();
    require_once __DIR__ . '/../clients/_reminders.php';
    if ($_POST['action'] === 'save_client_auto') {
        $uStmt = $db->prepare("INSERT INTO settings (setting_key,setting_value) VALUES (?,?) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
        $num = static fn(string $k, int $d, int $lo, int $hi) => (string)max($lo, min($hi, (int)($_POST[$k] ?? $d)));
        $updates = [
            'client_auto_invoice'         => isset($_POST['client_auto_invoice']) ? '1' : '0',
            'client_auto_invoice_before'  => $num('client_auto_invoice_before', 3, 0, 14),
            'client_auto_invoice_on_due'  => isset($_POST['client_auto_invoice_on_due']) ? '1' : '0',
            'client_auto_invoice_every'   => $num('client_auto_invoice_every', 7, 1, 30),
            'client_auto_invoice_max'     => $num('client_auto_invoice_max', 3, 0, 6),
            'client_auto_service'         => isset($_POST['client_auto_service']) ? '1' : '0',
            'client_auto_service_months'  => $num('client_auto_service_months', 6, 2, 24),
            'client_auto_statement'       => isset($_POST['client_auto_statement']) ? '1' : '0',
            'client_auto_statement_day'   => $num('client_auto_statement_day', 1, 1, 28),
            'client_auto_statement_min'   => $num('client_auto_statement_min', 1, 1, 100000000),
            'client_auto_whatsapp'        => isset($_POST['client_auto_whatsapp']) ? '1' : '0',
            'client_auto_from_hour'       => $num('client_auto_from_hour', 8, 0, 23),
            'client_auto_to_hour'         => $num('client_auto_to_hour', 19, 1, 24),
        ];
        if ((int)$updates['client_auto_to_hour'] <= (int)$updates['client_auto_from_hour']) $updates['client_auto_to_hour'] = (string)min(24, (int)$updates['client_auto_from_hour'] + 1);
        foreach ($updates as $k => $v) $uStmt->execute([$k, $v]);
        logActivity('update', 'settings', null, 'Automatic client reminders: invoices ' . ($updates['client_auto_invoice'] === '1' ? 'on' : 'off')
                    . ', services ' . ($updates['client_auto_service'] === '1' ? 'on' : 'off') . ', monthly statements ' . ($updates['client_auto_statement'] === '1' ? 'on' : 'off'));
        setFlash('success', 'Client reminder settings saved.');
    } else {
        // Send what is due now, by hand: the hours do not apply to a person pressing the button.
        $r = crSweep($db, 25, false, true);
        logActivity('notify', 'clients', null, 'Automatic client reminders run by hand: sent ' . $r['sent'] . ', failed ' . $r['failed']);
        $more = $r['planned'] - $r['sent'] - $r['failed'] - $r['skipped'];
        setFlash($r['failed'] ? 'warning' : 'success', 'Reminders sent: ' . $r['sent'] . ($r['failed'] ? ', failed: ' . $r['failed'] : '')
                 . ($more > 0 ? '. ' . $more . ' more are waiting and will go in the next rounds.' : '.'));
    }
    redirect(BASE_URL . '/modules/settings/messaging.php?tab=clients');
}

// ── POST: test SMS ────────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'test_sms') {
    header('Content-Type: application/json');
    require_once __DIR__ . '/../../includes/sms.php';
    $phone = trim($_POST['phone'] ?? '');
    if (!$phone) { echo json_encode(['ok' => false, 'error' => 'Phone number required']); exit; }
    $co     = getSetting('company_name', 'Mascardi');
    $result = sendSms($phone, "Test SMS from {$co} Management System. If you received this, SMS is configured correctly.", 'test', 0);
    echo json_encode($result);
    exit;
}

// ── POST: test WhatsApp ───────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'test_whatsapp') {
    header('Content-Type: application/json');
    require_once __DIR__ . '/../../includes/whatsapp.php';
    $phone = trim($_POST['phone'] ?? '');
    if (!$phone) { echo json_encode(['ok' => false, 'error' => 'Phone number required']); exit; }
    $co     = getSetting('company_name', 'Mascardi');
    $result = sendWhatsApp($phone, "Test WhatsApp message from *{$co}* Management System. If you received this, WhatsApp is configured correctly.", 'test', 0);
    echo json_encode($result);
    exit;
}

// ── POST: test Email ──────────────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'test_email') {
    header('Content-Type: application/json');
    require_once __DIR__ . '/../../includes/mailer.php';
    $toEmail = trim($_POST['email'] ?? '');
    if (!$toEmail || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
        echo json_encode(['ok' => false, 'error' => 'Valid email address required']); exit;
    }
    $co   = getSetting('company_name', 'Mascardi');
    $subj = "Test Email from {$co}";
    $body = "<p>This is a test email from the <strong>{$co}</strong> Management System.</p>
             <p>If you received this, your SMTP email configuration is working correctly.</p>";
    $result = sendMail($toEmail, $toEmail, $subj, mailTemplate($subj, $body), 'test', 0);
    echo json_encode($result);
    exit;
}

// ── Log data ──────────────────────────────────────────────────────────────────
$logPage   = max(1, (int)($_GET['lpage'] ?? 1));
$logPer    = 30;
$logOffset = ($logPage - 1) * $logPer;

try {
    $smsTotal   = (int)$db->query("SELECT COUNT(*) FROM sms_log")->fetchColumn();
    $smsList    = $db->query("SELECT channel, phone AS recipient, message AS content, ref_type, ref_id, status, created_at FROM sms_log")->fetchAll();
} catch (\Throwable $_) { $smsTotal = 0; $smsList = []; }

try {
    $emailTotal = (int)$db->query("SELECT COUNT(*) FROM email_logs")->fetchColumn();
    $emailList  = $db->query("SELECT 'email' AS channel, to_email AS recipient, subject AS content, reference_type AS ref_type, reference_id AS ref_id, status, created_at FROM email_logs")->fetchAll();
} catch (\Throwable $_) { $emailTotal = 0; $emailList = []; }

$logTotal = $smsTotal + $emailTotal;
$combined = array_merge($smsList, $emailList);
usort($combined, fn($a, $b) => strtotime($b['created_at']) - strtotime($a['created_at']));
$logs = array_slice($combined, $logOffset, $logPer);

$smsOk   = !empty($settings['at_api_key']) && !empty($settings['at_username']);
$shanOk  = !empty($settings['shanfix_client_id']) && !empty($settings['shanfix_api_key']);
$emailOk = !empty($settings['smtp_from_email']) && !empty($settings['smtp_host']);

// $waOk was read in four places on this page and assigned in none of them, so
// it was null everywhere: WhatsApp showed "Not Configured" however well it was
// connected, and every WhatsApp switch on the rules table rendered disabled.
// Anyone trying to turn customer WhatsApp alerts on found a control that could
// not be clicked and no reason given.
$waOk = whatsappEnabled();

include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-4">
    <div>
        <h5 class="mb-1"><i class="fa fa-comment-sms me-2 text-primary"></i>Messaging & Alerts</h5>
        <div class="text-muted small">Configure SMS, WhatsApp, and Email integrations and alert channel rules</div>
    </div>
    <a href="index.php" class="btn btn-sm btn-outline-secondary">
        <i class="fa fa-arrow-left me-1"></i>Back to Settings
    </a>
</div>

<!-- Status row -->
<div class="row g-3 mb-4">
    <div class="col-auto">
        <div class="d-flex align-items-center gap-2 px-3 py-2 rounded border" style="font-size:13px">
            <span class="badge bg-<?= $smsOk ? 'success' : 'secondary' ?>" style="font-size:10px">
                <?= $smsOk ? 'Active' : 'Not Configured' ?>
            </span>
            <i class="fa fa-comment-sms"></i> SMS via Africa's Talking
        </div>
    </div>
    <div class="col-auto">
        <div class="d-flex align-items-center gap-2 px-3 py-2 rounded border" style="font-size:13px">
            <span class="badge bg-<?= $waOk ? 'success' : 'secondary' ?>" style="font-size:10px">
                <?= $waOk ? 'Active' : 'Not Configured' ?>
            </span>
            <i class="fa fa-brands fa-whatsapp" style="color:#25d366"></i> WhatsApp via Twilio
        </div>
    </div>
    <div class="col-auto">
        <div class="d-flex align-items-center gap-2 px-3 py-2 rounded border" style="font-size:13px">
            <span class="badge bg-<?= $emailOk ? 'success' : 'secondary' ?>" style="font-size:10px">
                <?= $emailOk ? 'Active' : 'Not Configured' ?>
            </span>
            <i class="fa fa-envelope" style="color:#6366f1"></i> Email via SMTP
        </div>
    </div>
    <div class="col-auto">
        <div class="d-flex align-items-center gap-2 px-3 py-2 rounded border" style="font-size:13px">
            <span class="badge bg-info" style="font-size:10px"><?= number_format($logTotal) ?></span>
            Messages sent total
        </div>
    </div>
</div>

<!-- Tabs -->
<ul class="nav nav-tabs mb-4">
    <?php $tabs = [
        'credentials' => ['fa-key',         'API Credentials'],
        'rules'       => ['fa-sliders',      'Alert Rules'],
        'notify'      => ['fa-paper-plane',  'Documents & Updates'],
        'clients'     => ['fa-user-clock',   'Client Reminders'],
        'health'      => ['fa-stethoscope',   'Health Check'],
        'log'         => ['fa-list-check',   'Message Log'],
    ]; foreach ($tabs as $tid => [$icon, $lbl]): ?>
    <li class="nav-item">
        <a class="nav-link <?= $activeTab === $tid ? 'active' : '' ?>"
           href="?tab=<?= $tid ?>">
            <i class="fa <?= $icon ?> me-1"></i><?= $lbl ?>
        </a>
    </li>
    <?php endforeach; ?>
</ul>

<div class="tab-content">

<!-- ══ CREDENTIALS ═══════════════════════════════════════════════════════════ -->
<?php if ($activeTab === 'credentials'): ?>
<form method="POST">
<input type="hidden" name="action" value="save_credentials">

<div class="row g-4">

    <!-- Shanfix — the gateway that actually sends -->
    <div class="col-12">
        <div class="card border-primary">
            <div class="card-header d-flex align-items-center gap-2 bg-primary-subtle">
                <i class="fa fa-tower-broadcast text-primary"></i>
                <span class="fw-semibold">Shanfix SMS &mdash; the gateway</span>
                <span class="badge bg-<?= $shanOk ? 'success' : 'warning text-dark' ?> ms-auto" style="font-size:10px">
                    <?= $shanOk ? 'Sending' : 'Not set up' ?>
                </span>
            </div>
            <div class="card-body">
                <div class="alert alert-<?= $shanOk ? 'success' : 'warning' ?> py-2 small mb-3">
                    <i class="fa fa-info-circle me-1"></i>
                    <?php if ($shanOk): ?>
                        Every text the system sends &mdash; job updates, sale confirmations and
                        sign-in codes &mdash; goes through Shanfix. Africa&rsquo;s Talking is no
                        longer used for SMS (the call centre still uses it for voice).
                    <?php else: ?>
                        <strong>Shanfix is the SMS gateway now.</strong> Until these are filled in,
                        texts fall back to Africa&rsquo;s Talking below so nothing stops working
                        &mdash; but that fallback goes away the moment a client ID and key are saved.
                        Get them from the Shanfix dashboard under <strong>API &amp; Developers</strong>.
                    <?php endif; ?>
                </div>
                <div class="row g-3">
                    <div class="col-md-6">
                        <label class="form-label">Client ID <span class="text-danger">*</span></label>
                        <input type="text" name="shanfix_client_id" class="form-control font-monospace"
                               placeholder="from the Shanfix dashboard"
                               value="<?= e($settings['shanfix_client_id'] ?? '') ?>">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">API Key <span class="text-danger">*</span></label>
                        <input type="password" name="shanfix_api_key" class="form-control font-monospace"
                               placeholder="<?= $shanOk ? '•••••••• (unchanged if blank)' : 'paste the key' ?>"
                               autocomplete="new-password">
                        <?php if ($shanOk): ?>
                        <div class="form-text text-success"><i class="fa fa-check-circle me-1"></i>Key saved.</div>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Sender ID <span class="text-muted">(optional)</span></label>
                        <input type="text" name="shanfix_sender_id" class="form-control"
                               placeholder="MASCARDI — blank uses your first approved one"
                               value="<?= e($settings['shanfix_sender_id'] ?? '') ?>">
                        <div class="form-text">Must already be approved on the Shanfix account.</div>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label">Address <span class="text-muted">(only if it moves)</span></label>
                        <input type="text" name="shanfix_base_url" class="form-control font-monospace"
                               placeholder="https://sms.shanfixtechnology.com"
                               value="<?= e($settings['shanfix_base_url'] ?? '') ?>">
                    </div>
                </div>
            </div>
        </div>
    </div>

    <!-- Africa's Talking -->
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex align-items-center gap-2">
                <i class="fa fa-comment-sms text-primary"></i>
                <span class="fw-semibold">Africa&rsquo;s Talking <span class="text-muted fw-normal">&mdash; voice, and the SMS fallback</span></span>
                <span class="badge bg-<?= $smsOk ? 'success' : 'secondary' ?> ms-auto" style="font-size:10px">
                    <?= $smsOk ? 'Configured' : 'Not Set' ?>
                </span>
            </div>
            <div class="card-body">
                <div class="alert alert-secondary py-2 small mb-3">
                    <i class="fa fa-info-circle me-1"></i>
                    <?php if ($shanOk): ?>
                        No longer sends texts &mdash; Shanfix does. Keep these filled in: the call
                        centre uses the same account for voice.
                    <?php else: ?>
                        Still sending texts, because Shanfix is not set up yet. It will stop as soon
                        as it is. The call centre uses this account for voice either way.
                    <?php endif; ?>
                    Credentials: <strong>africastalking.com</strong> &rarr; Account &rarr; API Keys.
                </div>
                <div class="mb-3">
                    <label class="form-label">API Key <span class="text-danger">*</span></label>
                    <input type="password" name="at_api_key" class="form-control font-monospace"
                           placeholder="<?= $smsOk ? '•••••••• (unchanged if blank)' : 'atsk_xxxxxxxx' ?>"
                           autocomplete="new-password">
                    <?php if ($smsOk): ?>
                    <div class="form-text text-success"><i class="fa fa-check-circle me-1"></i>API key is saved.</div>
                    <?php endif; ?>
                </div>
                <div class="mb-3">
                    <label class="form-label">Username <span class="text-danger">*</span></label>
                    <input type="text" name="at_username" class="form-control"
                           placeholder="sandbox or your AT username"
                           value="<?= e($settings['at_username'] ?? '') ?>">
                </div>
                <div class="mb-3">
                    <label class="form-label">Sender ID <span class="text-muted">(optional)</span></label>
                    <input type="text" name="at_sender_id" class="form-control"
                           placeholder="MASCARDI or leave blank"
                           value="<?= e($settings['at_sender_id'] ?? '') ?>">
                </div>
                <div class="border rounded p-3 bg-light">
                    <div class="fw-semibold small mb-2"><i class="fa fa-flask me-1"></i>Test SMS</div>
                    <div class="input-group input-group-sm">
                        <input type="text" id="testSmsPhone" class="form-control" placeholder="+254712345678">
                        <button type="button" class="btn btn-outline-primary" id="btnTestSms">Send Test</button>
                    </div>
                    <div id="testSmsResult" class="mt-2 small"></div>
                </div>
            </div>
        </div>
    </div>

    <!-- WhatsApp: configured in its own module now -->
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header d-flex align-items-center gap-2">
                <i class="fa fa-brands fa-whatsapp" style="color:#25d366"></i>
                <span class="fw-semibold">WhatsApp</span>
                <?php
                // Asked of the live connection rather than of a saved credential:
                // the old badge here said "Configured" for a Twilio account that
                // had never sent a message.
                require_once __DIR__ . '/../whatsapp/_wa.php';
                $waLive = false; $waWhere = '';
                try {
                    if (waConfigured()) { $st = waDriverStatus(false);
                        $waLive = $st['state'] === 'connected'; $waWhere = $st['label']; }
                } catch (\Throwable $e) { $waWhere = 'Could not be checked'; }
                ?>
                <span class="badge bg-<?= $waLive ? 'success' : 'secondary' ?> ms-auto" style="font-size:10px">
                    <?= $waLive ? 'Connected' : e($waWhere ?: 'Not set up') ?>
                </span>
            </div>
            <div class="card-body">
                <p class="small text-muted">
                    WhatsApp is set up in its own place now — one connection the whole team
                    shares, with the conversations kept against each customer. An administrator
                    links the company phone once by scanning a code, and everybody with
                    WhatsApp rights can send from their own login after that.
                </p>
                <p class="small text-muted">
                    The Twilio fields that used to be here collected credentials nothing read.
                    They have been taken out rather than left to look meaningful.
                </p>
                <div class="d-flex gap-2 flex-wrap">
                    <?php if (isSuperAdmin() || hasRole(['admin','general_manager'])): ?>
                    <a href="<?= BASE_URL ?>/modules/whatsapp/connect.php" class="btn btn-sm btn-success">
                        <i class="fa fa-qrcode me-1"></i>WhatsApp Setup</a>
                    <?php endif; ?>
                    <?php if (canAccess('whatsapp')): ?>
                    <a href="<?= BASE_URL ?>/modules/whatsapp/index.php" class="btn btn-sm btn-outline-secondary">
                        <i class="fa fa-inbox me-1"></i>Open the inbox</a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <!-- Email SMTP note -->
    <div class="col-12">
        <div class="card border-<?= $emailOk ? 'success' : 'warning' ?>">
            <div class="card-header d-flex align-items-center gap-2">
                <i class="fa fa-envelope" style="color:#6366f1"></i>
                <span class="fw-semibold">Email — SMTP</span>
                <span class="badge bg-<?= $emailOk ? 'success' : 'warning text-dark' ?> ms-auto" style="font-size:10px">
                    <?= $emailOk ? 'Configured' : 'Not Set' ?>
                </span>
            </div>
            <div class="card-body">
                <div class="row g-3 align-items-center">
                    <div class="col-md-8">
                        <?php if ($emailOk): ?>
                        <p class="mb-1 text-success"><i class="fa fa-check-circle me-1"></i>
                            SMTP is configured — sending from <strong><?= e($settings['smtp_from_email']) ?></strong> via <strong><?= e($settings['smtp_host']) ?></strong>.
                        </p>
                        <p class="text-muted small mb-0">Email alert rules are available. Go to the <strong>Alert Rules</strong> tab to enable email notifications per event.</p>
                        <?php else: ?>
                        <p class="mb-1 text-warning"><i class="fa fa-triangle-exclamation me-1"></i>
                            SMTP is not yet configured. Email alert rules will be disabled until credentials are saved.
                        </p>
                        <p class="text-muted small mb-0">Configure your SMTP credentials in <strong>Settings → Email</strong> then return here to enable email alerts.</p>
                        <?php endif; ?>
                    </div>
                    <div class="col-md-4 text-md-end">
                        <a href="index.php?tab=email" class="btn btn-outline-primary btn-sm">
                            <i class="fa fa-gear me-1"></i>Configure SMTP
                        </a>
                        <?php if ($emailOk): ?>
                        <div class="mt-2">
                            <div class="input-group input-group-sm">
                                <input type="text" id="testEmailAddr" class="form-control" placeholder="test@example.com">
                                <button type="button" class="btn btn-outline-primary" id="btnTestEmail">Test</button>
                            </div>
                            <div id="testEmailResult" class="mt-1 small"></div>
                        </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>

</div>
<div class="mt-4">
    <button type="submit" class="btn btn-primary px-5"><i class="fa fa-save me-2"></i>Save SMS & WhatsApp Credentials</button>
</div>
</form>

<!-- ══ RULES ══════════════════════════════════════════════════════════════════ -->
<?php elseif ($activeTab === 'rules'): ?>

<div class="row g-4">
    <div class="col-lg-9">
        <form method="POST">
        <input type="hidden" name="action" value="save_rules">
        <div class="card">
            <div class="card-header fw-semibold">
                <i class="fa fa-sliders me-2 text-primary"></i>Alert Channel Rules
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                <table class="table table-bordered align-middle mb-0" style="font-size:13.5px">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-3" style="width:35%">Event</th>
                            <th class="text-center" style="width:13%">
                                <i class="fa fa-bell me-1 text-primary"></i>In-App
                            </th>
                            <th class="text-center" style="width:13%">
                                <i class="fa fa-comment-sms me-1 text-info"></i>SMS
                                <?php if (!$smsOk): ?><span class="badge bg-secondary ms-1" style="font-size:9px">Not set</span><?php endif; ?>
                            </th>
                            <th class="text-center" style="width:13%">
                                <i class="fa fa-brands fa-whatsapp me-1" style="color:#25d366"></i>WhatsApp
                                <?php if (!$waOk): ?><span class="badge bg-secondary ms-1" style="font-size:9px">Not set</span><?php endif; ?>
                            </th>
                            <th class="text-center" style="width:13%">
                                <i class="fa fa-envelope me-1" style="color:#6366f1"></i>Email
                                <?php if (!$emailOk): ?><span class="badge bg-secondary ms-1" style="font-size:9px">Not set</span><?php endif; ?>
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($ruleEvents as $ev => $label): ?>
                        <tr>
                            <td class="ps-3">
                                <div class="fw-medium"><?= $label ?></div>
                                <div class="text-muted small">
                                    <?php echo match($ev) {
                                        'sale'         => 'Notifies buyer on purchase confirmation',
                                        'job_complete' => 'Notifies vehicle owner when job is done',
                                        'payment'      => 'Sends receipt to client on file',
                                        'booking'      => 'Sends confirmation to client on booking',
                                        default        => '',
                                    }; ?>
                                </div>
                            </td>
                            <td class="text-center">
                                <span class="badge bg-success-subtle text-success border border-success-subtle">
                                    <i class="fa fa-check me-1"></i>Always On
                                </span>
                            </td>
                            <td class="text-center">
                                <div class="form-check form-switch d-inline-block">
                                    <input class="form-check-input" type="checkbox"
                                           name="alert_sms_<?= $ev ?>"
                                           <?= !$smsOk ? 'disabled title="Configure SMS credentials first"' : '' ?>
                                           <?= ($settings["alert_sms_{$ev}"] ?? '0') === '1' ? 'checked' : '' ?>>
                                </div>
                            </td>
                            <td class="text-center">
                                <div class="form-check form-switch d-inline-block">
                                    <input class="form-check-input" type="checkbox"
                                           name="alert_whatsapp_<?= $ev ?>"
                                           <?= !$waOk ? 'disabled title="Configure WhatsApp credentials first"' : '' ?>
                                           <?= ($settings["alert_whatsapp_{$ev}"] ?? '0') === '1' ? 'checked' : '' ?>>
                                </div>
                            </td>
                            <td class="text-center">
                                <div class="form-check form-switch d-inline-block">
                                    <input class="form-check-input" type="checkbox"
                                           name="alert_email_<?= $ev ?>"
                                           <?= !$emailOk ? 'disabled title="Configure SMTP email credentials first"' : '' ?>
                                           <?= ($settings["alert_email_{$ev}"] ?? '0') === '1' ? 'checked' : '' ?>>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </div>
            <div class="card-footer bg-white d-flex align-items-center justify-content-between">
                <span class="text-muted small">In-App alerts are always enabled and cannot be disabled.</span>
                <button type="submit" class="btn btn-primary btn-sm px-4">
                    <i class="fa fa-save me-1"></i>Save Rules
                </button>
            </div>
        </div>
        </form>
    </div>
    <div class="col-lg-3">
        <div class="card">
            <div class="card-header fw-semibold"><i class="fa fa-circle-info me-2 text-primary"></i>How It Works</div>
            <div class="card-body" style="font-size:13px">
                <p class="text-muted mb-2">When a key event occurs in the system:</p>
                <ul class="text-muted ps-3 mb-3" style="line-height:2">
                    <li><strong>In-App</strong> — always fires; visible in the bell menu</li>
                    <li><strong>SMS</strong> — text to customer's phone via Africa's Talking</li>
                    <li><strong>WhatsApp</strong> — message via Twilio</li>
                    <li><strong>Email</strong> — formatted email via your SMTP server</li>
                </ul>
                <div class="alert alert-warning py-2 small mb-0">
                    <i class="fa fa-triangle-exclamation me-1"></i>
                    SMS and WhatsApp require a phone number on file. Email requires an email address on file.
                </div>
            </div>
        </div>
        <?php if (!$smsOk || !$waOk || !$emailOk): ?>
        <div class="card mt-3">
            <div class="card-body py-3 small text-muted">
                <i class="fa fa-lock me-1"></i>
                <?= !$emailOk ? '<a href="index.php?tab=email">Configure SMTP</a> to enable email alerts.' : '' ?>
                <?= (!$smsOk || !$waOk) ? ' <a href="?tab=credentials">Configure SMS/WhatsApp</a> to enable those channels.' : '' ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

<!-- ══ DOCUMENTS & UPDATES ═══════════════════════════════════════════════════ -->
<?php elseif ($activeTab === 'notify'): ?>

<div class="row g-4">
    <div class="col-lg-9">
        <form method="POST">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_notify">
        <div class="card">
            <div class="card-header fw-semibold">
                <i class="fa fa-paper-plane me-2 text-primary"></i>Who hears about what
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                <table class="table table-bordered align-middle mb-0" style="font-size:13.5px">
                    <thead class="table-light">
                        <tr>
                            <th class="ps-3" style="width:40%">When this happens</th>
                            <th class="text-center" style="width:20%">
                                <i class="fa fa-brands fa-whatsapp me-1" style="color:#25d366"></i>The customer
                                <?php if (!$waOk): ?><span class="badge bg-secondary ms-1" style="font-size:9px">Not connected</span><?php endif; ?>
                            </th>
                            <th class="text-center" style="width:20%">
                                <i class="fa fa-envelope me-1" style="color:#6366f1"></i>The team, by email
                                <?php if (!$emailOk): ?><span class="badge bg-secondary ms-1" style="font-size:9px">Not set</span><?php endif; ?>
                            </th>
                            <th class="text-center" style="width:20%">
                                <i class="fa fa-brands fa-whatsapp me-1" style="color:#25d366"></i>The team, on WhatsApp
                            </th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php
                    $clientAble = dispatchClientEvents();
                    foreach (dispatchEvents() as $ev => $label):
                        $hasDoc = in_array($ev, ['reservation','deposit','quotation','invoice','booking'], true);
                    ?>
                        <tr>
                            <td class="ps-3">
                                <div class="fw-medium"><?= e($label) ?></div>
                                <div class="text-muted small">
                                    <?php if ($hasDoc): ?>
                                        The customer gets a private link they can open without
                                        logging in. It expires after two weeks.
                                    <?php elseif ($ev === 'delivery'): ?>
                                        A thank-you to the customer. No document — the delivery
                                        note is signed on paper at handover.
                                    <?php else: ?>
                                        Team only. There is nobody outside the showroom to tell.
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td class="text-center">
                                <?php if (in_array($ev, $clientAble, true)): ?>
                                <div class="form-check form-switch d-inline-block">
                                    <input class="form-check-input" type="checkbox"
                                           name="notify_client_<?= $ev ?>"
                                           <?= dispatchOn($ev, 'client') ? 'checked' : '' ?>>
                                </div>
                                <?php else: ?>
                                    <span class="text-muted small">—</span>
                                <?php endif; ?>
                            </td>
                            <td class="text-center">
                                <div class="form-check form-switch d-inline-block">
                                    <input class="form-check-input" type="checkbox"
                                           name="notify_email_<?= $ev ?>"
                                           <?= !$emailOk ? 'disabled title="Configure SMTP email first"' : '' ?>
                                           <?= dispatchOn($ev, 'email') ? 'checked' : '' ?>>
                                </div>
                            </td>
                            <td class="text-center">
                                <div class="form-check form-switch d-inline-block">
                                    <input class="form-check-input" type="checkbox"
                                           name="notify_whatsapp_<?= $ev ?>"
                                           <?= dispatchOn($ev, 'whatsapp') ? 'checked' : '' ?>>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
                <?php /* The customer's other channels. The switches above decide
                         whether the customer hears about an event at all; these
                         decide where, besides WhatsApp. Only for numbers that
                         belong to a client on file, and every message is recorded
                         on their account (Clients › their account › Notifications). */
                      require_once __DIR__ . '/../../includes/client_notify.php'; ?>
                <div class="px-3 py-3" style="border-top:1px solid #eef0f7;background:#fafbff">
                    <div class="fw-semibold mb-1"><i class="fa fa-satellite-dish me-1 text-primary"></i>Where else the customer hears it</div>
                    <div class="text-muted small mb-2">For a customer on file (matched by phone), each message above also goes to:</div>
                    <div class="d-flex flex-wrap gap-4">
                        <?php foreach (['portal' => ['Their client portal inbox', 'fa-bell'], 'email' => ['E-mail', 'fa-envelope'], 'sms' => ['SMS (charged per message)', 'fa-comment-sms']] as $__ch => [$__lbl, $__ic]): ?>
                        <div class="form-check form-switch">
                            <input class="form-check-input" type="checkbox" id="cc_<?= $__ch ?>" name="client_channel_<?= $__ch ?>" <?= cnAutoOn($__ch) ? 'checked' : '' ?>>
                            <label class="form-check-label small" for="cc_<?= $__ch ?>"><i class="fa <?= $__ic ?> me-1"></i><?= e($__lbl) ?></label>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            </div>
            <div class="card-footer bg-white d-flex align-items-center justify-content-between">
                <span class="text-muted small">The bell inside the system always fires; it is the record.</span>
                <button type="submit" class="btn btn-primary btn-sm px-4">
                    <i class="fa fa-save me-1"></i>Save
                </button>
            </div>
        </div>
        </form>

<!-- ── Chasing a lead nobody has contacted ─────────────────────────────────── -->
<form method="POST">
<input type="hidden" name="action" value="save_nudge">
<div class="card mt-4">
    <div class="card-header d-flex align-items-center gap-2">
        <i class="fa fa-user-clock text-primary" style="font-size:17px"></i>
        <span>Automatic follow-up on quiet leads</span>
        <span class="badge bg-<?= ($settings['lead_nudge_enabled'] ?? '1') === '1' ? 'success' : 'secondary' ?> ms-auto">
            <?= ($settings['lead_nudge_enabled'] ?? '1') === '1' ? 'On' : 'Off' ?>
        </span>
    </div>
    <div class="card-body">
        <div class="alert alert-info py-2 small mb-3">
            <i class="fa fa-info-circle me-1"></i>
            Once a day the system looks for leads nobody has touched for a while and sends
            one message from Karl, on WhatsApp and by email. Lost leads and delivered ones
            are left alone. A lead is chased once and then rested, because a lead that stays
            quiet after that needs a person, not a second message.
        </div>
        <?php if (getSetting('crm_auto_enabled', '0') === '1' && getSetting('crm_auto_checkin_on', '1') === '1'): ?>
        <div class="alert alert-secondary py-2 small mb-3">
            <i class="fa fa-robot me-1"></i>
            Karl's <a href="<?= BASE_URL ?>/modules/crm/auto_messages.php">automatic messages</a> are on and already check in with
            Hot, Lukewarm and Cold leads every fortnight, so this follow-up now covers only leads that have reserved or
            ordered a car.
        </div>
        <?php endif; ?>

        <div class="form-check form-switch mb-3">
            <input class="form-check-input" type="checkbox" role="switch" value="1"
                   name="lead_nudge_enabled" id="nudgeOn"
                   <?= ($settings['lead_nudge_enabled'] ?? '1') === '1' ? 'checked' : '' ?>>
            <label class="form-check-label" for="nudgeOn">
                <strong>Chase quiet leads automatically</strong>
                <div class="text-muted small">Off, and nothing is sent whatever else is set here.</div>
            </label>
        </div>

        <div class="row g-3 mb-3">
            <div class="col-md-4">
                <label class="form-label">Treat as quiet after</label>
                <div class="input-group input-group-sm">
                    <input type="number" name="lead_nudge_days" class="form-control" min="1" max="180"
                           value="<?= e($settings['lead_nudge_days'] ?? '14') ?>">
                    <span class="input-group-text">days</span>
                </div>
            </div>
            <div class="col-md-4">
                <label class="form-label">Then leave alone for</label>
                <div class="input-group input-group-sm">
                    <input type="number" name="lead_nudge_cooldown" class="form-control" min="1" max="365"
                           value="<?= e($settings['lead_nudge_cooldown'] ?? '30') ?>">
                    <span class="input-group-text">days</span>
                </div>
            </div>
            <div class="col-md-4">
                <label class="form-label">At most per run</label>
                <div class="input-group input-group-sm">
                    <input type="number" name="lead_nudge_cap" class="form-control" min="1" max="500"
                           value="<?= e($settings['lead_nudge_cap'] ?? '40') ?>">
                    <span class="input-group-text">leads</span>
                </div>
            </div>
        </div>

        <div class="d-flex gap-4 flex-wrap mb-3">
            <div class="form-check">
                <input class="form-check-input" type="checkbox" value="1"
                       name="lead_nudge_whatsapp" id="nudgeWa"
                       <?= ($settings['lead_nudge_whatsapp'] ?? '1') === '1' ? 'checked' : '' ?>>
                <label class="form-check-label" for="nudgeWa">Send on WhatsApp</label>
            </div>
            <div class="form-check">
                <input class="form-check-input" type="checkbox" value="1"
                       name="lead_nudge_email" id="nudgeMail"
                       <?= ($settings['lead_nudge_email'] ?? '1') === '1' ? 'checked' : '' ?>>
                <label class="form-check-label" for="nudgeMail">Send by email</label>
            </div>
        </div>

        <div>
            <label class="form-label">What Karl says</label>
            <textarea name="lead_nudge_message" class="form-control" rows="4"
                      placeholder="Leave blank to use the standard wording"><?= e($settings['lead_nudge_message'] ?? '') ?></textarea>
            <div class="form-text">
                Leave it blank and the standard wording is used. It goes out as written, on both
                channels, with nothing added &mdash; so read it back as a customer would.
            </div>
        </div>

        <div class="mt-3">
            <button class="btn btn-primary px-4"><i class="fa fa-check me-2"></i>Save follow-up settings</button>
        </div>
    </div>
</div>
</form>
    </div>

    <div class="col-lg-3">
        <div class="card">
            <div class="card-header fw-semibold">
                <i class="fa fa-circle-info me-2 text-primary"></i>What the customer gets
            </div>
            <div class="card-body" style="font-size:13px">
                <p class="text-muted mb-2">
                    A message in the same WhatsApp thread the team uses, so whoever picks up the
                    phone next can see exactly what the system already told them.
                </p>
                <p class="text-muted mb-2">
                    Where there is a document, it goes as a link. The link is signed, it names
                    the one record it opens, and it shows the customer their own summary — not
                    the internal print view with the showroom's costs and margins on it.
                </p>
                <div class="alert alert-warning py-2 small mb-0">
                    <i class="fa fa-triangle-exclamation me-1"></i>
                    A customer with no phone number on file cannot be reached, and nothing
                    will be sent. Quotation and invoice links also need the record to be
                    attached to a client.
                </div>
            </div>
        </div>

        <div class="card mt-3">
            <div class="card-body py-3 small">
                <div class="fw-semibold mb-1"><i class="fa fa-robot me-1 text-primary"></i>Automatic messages to leads</div>
                <p class="text-muted mb-2">Karl's welcome a day after every new lead, and his check-in every 14 days while a lead is Hot,
                    Lukewarm or Cold, are set up on their own page.</p>
                <a href="<?= BASE_URL ?>/modules/crm/auto_messages.php" class="btn btn-sm btn-outline-primary">Automatic messages
                    <span class="badge bg-<?= getSetting('crm_auto_enabled', '0') === '1' ? 'success' : 'secondary' ?> ms-1"><?= getSetting('crm_auto_enabled', '0') === '1' ? 'On' : 'Off' ?></span></a>
            </div>
        </div>

        <?php if (!$waOk): ?>
        <div class="card mt-3 border-warning">
            <div class="card-body py-3 small">
                <i class="fa fa-plug me-1 text-warning"></i>
                WhatsApp is not connected, so none of these will send however they are set.
                <a href="<?= BASE_URL ?>/modules/whatsapp/connect.php">Connect WhatsApp</a>.
            </div>
        </div>
        <?php endif; ?>

        <?php
        // Staff WhatsApp is only as good as the numbers on file, and this is the
        // question people actually need answered before switching it on.
        $withPhone = 0; $activeStaff = 0;
        try {
            dispatchMigrate($db);
            $activeStaff = (int)$db->query("SELECT COUNT(*) FROM users WHERE status='active'")->fetchColumn();
            $withPhone   = (int)$db->query("SELECT COUNT(*) FROM users
                                             WHERE status='active' AND phone IS NOT NULL AND phone <> ''")->fetchColumn();
        } catch (\Throwable $e) {}
        ?>
        <div class="card mt-3">
            <div class="card-body py-3 small text-muted">
                <i class="fa fa-user-group me-1"></i>
                <strong><?= $withPhone ?></strong> of <?= $activeStaff ?> active staff have a
                phone number on file.
                <?php if ($withPhone < $activeStaff): ?>
                    The rest cannot receive team WhatsApp.
                    <a href="<?= BASE_URL ?>/modules/users/index.php">Add their numbers</a>.
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- ══ CLIENT REMINDERS ═══════════════════════════════════════════════════════ -->
<?php elseif ($activeTab === 'clients'):
    require_once __DIR__ . '/../clients/_reminders.php';
    $crc     = crConfig();
    $crPlan  = crPlan($db, array_merge($crc, ['invoice' => true, 'service' => true, 'statement' => true]));
    $crOn    = ['invoice' => $crc['invoice'], 'service' => $crc['service'], 'statement' => $crc['statement']];
    $crCount = ['invoice' => 0, 'service' => 0, 'statement' => 0];
    foreach ($crPlan as $p) $crCount[$p['kind']]++;
    $crChans = crChannels($crc);
    $crLast  = (int)getSetting('client_auto_last_sweep', '0');
    $crRecent = crRecent($db, 25);
    $crLabels = ['invoice' => ['Invoices due', 'fa-file-invoice-dollar', 'primary'], 'service' => ['Service due', 'fa-screwdriver-wrench', 'success'], 'statement' => ['Monthly statements', 'fa-file-lines', 'info']];
?>
<div class="row g-4">
    <div class="col-lg-7">
        <form method="POST">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_client_auto">
        <div class="card">
            <div class="card-header fw-semibold"><i class="fa fa-user-clock me-2 text-primary"></i>Automatic reminders to clients</div>
            <div class="card-body">
                <p class="text-muted small">Each reminder goes once, is recorded on the client's account, and only in the daytime. Finance-plan instalments have their own reminders under Finance › Settings.</p>

                <div class="border rounded-3 p-3 mb-3">
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" id="cai" name="client_auto_invoice" <?= $crc['invoice'] ? 'checked' : '' ?>>
                        <label class="form-check-label fw-semibold" for="cai"><i class="fa fa-file-invoice-dollar me-1 text-primary"></i>Workshop invoices: before, on and after the due date</label>
                    </div>
                    <div class="row g-2 align-items-end small">
                        <div class="col-sm-3"><label class="form-label small mb-1">Days before</label><input type="number" class="form-control form-control-sm" name="client_auto_invoice_before" min="0" max="14" value="<?= (int)$crc['inv_before'] ?>"></div>
                        <div class="col-sm-3"><label class="form-label small mb-1">When late, every</label><div class="input-group input-group-sm"><input type="number" class="form-control" name="client_auto_invoice_every" min="1" max="30" value="<?= (int)$crc['inv_every'] ?>"><span class="input-group-text">days</span></div></div>
                        <div class="col-sm-3"><label class="form-label small mb-1">At most</label><div class="input-group input-group-sm"><input type="number" class="form-control" name="client_auto_invoice_max" min="0" max="6" value="<?= (int)$crc['inv_max'] ?>"><span class="input-group-text">times</span></div></div>
                        <div class="col-sm-3"><div class="form-check mb-1"><input class="form-check-input" type="checkbox" id="caid" name="client_auto_invoice_on_due" <?= $crc['inv_on_due'] ? 'checked' : '' ?>><label class="form-check-label small" for="caid">On the day</label></div></div>
                    </div>
                    <div class="text-muted small mt-2">An invoice without a due date is taken as due 30 days after it was raised. After the last late reminder, the system stops: that client needs a call.</div>
                </div>

                <div class="border rounded-3 p-3 mb-3">
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" id="cas" name="client_auto_service" <?= $crc['service'] ? 'checked' : '' ?>>
                        <label class="form-check-label fw-semibold" for="cas"><i class="fa fa-screwdriver-wrench me-1 text-success"></i>Service due: bring their car back</label>
                    </div>
                    <div class="row g-2 align-items-end small">
                        <div class="col-sm-5"><label class="form-label small mb-1">When the last service was</label><div class="input-group input-group-sm"><input type="number" class="form-control" name="client_auto_service_months" min="2" max="24" value="<?= (int)$crc['svc_months'] ?>"><span class="input-group-text">months ago</span></div></div>
                    </div>
                    <div class="text-muted small mt-2">Once per service, for cars serviced with us, and not when a booking is already open.</div>
                </div>

                <div class="border rounded-3 p-3 mb-3">
                    <div class="form-check form-switch mb-2">
                        <input class="form-check-input" type="checkbox" id="cast" name="client_auto_statement" <?= $crc['statement'] ? 'checked' : '' ?>>
                        <label class="form-check-label fw-semibold" for="cast"><i class="fa fa-file-lines me-1 text-info"></i>Monthly statement by e-mail</label>
                    </div>
                    <div class="row g-2 align-items-end small">
                        <div class="col-sm-4"><label class="form-label small mb-1">On day of the month</label><input type="number" class="form-control form-control-sm" name="client_auto_statement_day" min="1" max="28" value="<?= (int)$crc['stmt_day'] ?>"></div>
                        <div class="col-sm-5"><label class="form-label small mb-1">To clients owing at least</label><div class="input-group input-group-sm"><span class="input-group-text">KES</span><input type="number" class="form-control" name="client_auto_statement_min" min="1" value="<?= (int)$crc['stmt_min'] ?>"></div></div>
                    </div>
                    <div class="text-muted small mt-2">Last month's statement, with opening and closing balances, to every active client with a balance and an e-mail address.</div>
                </div>

                <div class="border rounded-3 p-3">
                    <div class="fw-semibold small mb-2"><i class="fa fa-satellite-dish me-1 text-primary"></i>How they go</div>
                    <div class="row g-2 align-items-end small">
                        <div class="col-sm-6"><label class="form-label small mb-1">Sending hours</label>
                            <div class="input-group input-group-sm"><input type="number" class="form-control" name="client_auto_from_hour" min="0" max="23" value="<?= (int)$crc['from_hour'] ?>"><span class="input-group-text">:00 to</span><input type="number" class="form-control" name="client_auto_to_hour" min="1" max="24" value="<?= (int)$crc['to_hour'] ?>"><span class="input-group-text">:00</span></div></div>
                        <div class="col-sm-6"><div class="form-check form-switch mb-1"><input class="form-check-input" type="checkbox" id="caw" name="client_auto_whatsapp" <?= $crc['whatsapp'] ? 'checked' : '' ?>><label class="form-check-label small" for="caw">Also on WhatsApp, when it is connected</label></div></div>
                    </div>
                    <div class="text-muted small mt-2">Now going by: <b><?= $crChans ? e(implode(', ', array_map(static fn($c) => cnChannelMeta()[$c][0], $crChans))) : 'no channel' ?></b>. The portal, e-mail and SMS switches are under <a href="?tab=notify">Documents &amp; Updates › Where else the customer hears it</a>.</div>
                </div>
            </div>
            <div class="card-footer bg-white d-flex justify-content-end"><button class="btn btn-primary btn-sm px-4"><i class="fa fa-save me-1"></i>Save</button></div>
        </div>
        </form>
    </div>

    <div class="col-lg-5">
        <div class="card mb-4">
            <div class="card-header fw-semibold"><i class="fa fa-list-check me-2 text-primary"></i>Waiting to go now</div>
            <div class="card-body">
                <div class="d-flex gap-2 flex-wrap mb-3">
                    <?php foreach ($crLabels as $kk => [$lbl, $ic, $tone]): ?>
                    <span class="badge rounded-pill text-bg-<?= $crOn[$kk] ? $tone : 'light border' ?> px-3 py-2"><i class="fa <?= $ic ?> me-1"></i><?= e($lbl) ?>: <?= $crCount[$kk] ?><?= $crOn[$kk] ? '' : ' (off)' ?></span>
                    <?php endforeach; ?>
                </div>
                <?php if ($crPlan): ?>
                <div class="small" style="max-height:300px;overflow:auto">
                    <?php foreach (array_slice($crPlan, 0, 40) as $p): ?>
                    <div class="d-flex justify-content-between gap-2 py-1 border-bottom <?= $crOn[$p['kind']] ? '' : 'opacity-50' ?>">
                        <span><i class="fa <?= $crLabels[$p['kind']][1] ?> me-1 text-muted"></i><a href="<?= BASE_URL ?>/modules/clients/view.php?id=<?= (int)$p['client']['id'] ?>#messages"><?= e($p['client']['name']) ?></a></span>
                        <span class="text-muted text-end"><?= e($p['what']) ?></span>
                    </div>
                    <?php endforeach; ?>
                    <?php if (count($crPlan) > 40): ?><div class="text-muted pt-2">…and <?= count($crPlan) - 40 ?> more.</div><?php endif; ?>
                </div>
                <?php else: ?>
                <div class="text-muted small">Nothing is due right now.</div>
                <?php endif; ?>
                <div class="text-muted small mt-2">Greyed items are for a reminder that is switched off: they show what it would send.</div>
                <?php if (array_sum(array_map(static fn($kk) => $crOn[$kk] ? $crCount[$kk] : 0, array_keys($crCount)))): ?>
                <form method="POST" class="mt-3" onsubmit="return confirm('Send the reminders that are due now (up to 25)?')">
                    <?= csrfField() ?><input type="hidden" name="action" value="run_client_auto">
                    <button class="btn btn-sm btn-success"><i class="fa fa-paper-plane me-1"></i>Send what is due now</button>
                </form>
                <?php endif; ?>
            </div>
            <div class="card-footer bg-white small text-muted">
                Last automatic run: <?= $crLast ? e((string)cpVal($db, "SELECT DATE_FORMAT(FROM_UNIXTIME(?), '%e %b %Y, %H:%i')", [$crLast], '')) : 'never' ?>. It runs on its own while anyone is signed in. For the days nobody is, add a cron job:<br>
                <code style="font-size:11px">0 8-18 * * * php <?= e(BASE_PATH) ?>/modules/clients/cron_reminders.php</code>
            </div>
        </div>

        <div class="card">
            <div class="card-header fw-semibold"><i class="fa fa-clock-rotate-left me-2 text-primary"></i>Recently sent</div>
            <div class="card-body p-0">
                <?php if ($crRecent): ?>
                <table class="table table-sm mb-0 small">
                    <tbody>
                    <?php foreach ($crRecent as $r): ?>
                    <tr>
                        <td class="ps-3"><i class="fa <?= $crLabels[$r['kind']][1] ?? 'fa-bell' ?> text-muted me-1"></i><a href="<?= BASE_URL ?>/modules/clients/view.php?id=<?= (int)$r['client_id'] ?>#messages"><?= e($r['name'] ?? ('#' . $r['client_id'])) ?></a></td>
                        <?php $stg = (string)$r['stage'];
                              $stgLbl = match (true) {
                                  $stg === 'before' => 'Invoice due soon', $stg === 'due' => 'Invoice due today',
                                  str_starts_with($stg, 'over') => 'Invoice late, reminder ' . substr($stg, 4),
                                  str_starts_with($stg, 'svc-') => 'Service due (last ' . date('j M Y', strtotime(substr($stg, 4))) . ')',
                                  str_starts_with($stg, 'stmt-') => 'Statement for ' . date('M Y', strtotime(substr($stg, 5) . '-01')),
                                  default => $stg,
                              }; ?>
                        <td class="text-muted"><?= e($stgLbl) ?></td>
                        <td><span class="badge text-bg-<?= $r['status'] === 'sent' ? 'success' : ($r['status'] === 'failed' ? 'danger' : 'secondary') ?>" title="<?= e((string)$r['detail']) ?>"><?= e($r['status']) ?></span></td>
                        <td class="text-muted pe-3 text-end"><?= e(date('j M, H:i', strtotime((string)$r['created_at']))) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                <?php else: ?>
                <div class="text-muted small p-3">No automatic reminders yet.</div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<!-- ══ LOG ════════════════════════════════════════════════════════════════════ -->
<?php elseif ($activeTab === 'log'): ?>

<div class="card">
    <div class="card-header d-flex align-items-center gap-2 flex-wrap">
        <i class="fa fa-list-check me-1 text-primary"></i>
        <span class="fw-semibold">Message Log</span>
        <span class="badge bg-secondary ms-auto"><?= number_format($logTotal) ?> total</span>
        <div class="d-flex gap-2 ms-2 flex-wrap" style="font-size:12px">
            <span class="badge bg-info-subtle text-info border border-info-subtle">
                <i class="fa fa-comment-sms me-1"></i>SMS/WA: <?= number_format($smsTotal) ?>
            </span>
            <span class="badge bg-primary-subtle text-primary border border-primary-subtle">
                <i class="fa fa-envelope me-1"></i>Email: <?= number_format($emailTotal) ?>
            </span>
        </div>
    </div>
    <div class="card-body p-0">
    <?php if (empty($logs)): ?>
        <div class="text-center py-5 text-muted">
            <i class="fa fa-comment-slash fa-2x mb-2 d-block opacity-25"></i>
            No messages sent yet.
        </div>
    <?php else: ?>
        <table class="table table-hover align-middle mb-0" style="font-size:13px">
            <thead>
                <tr>
                    <th class="ps-3">Date / Time</th>
                    <th>Channel</th>
                    <th>Recipient</th>
                    <th>Message / Subject</th>
                    <th>Reference</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($logs as $l): ?>
                <tr>
                    <td class="ps-3 text-muted small"><?= fmtDate($l['created_at'], 'd M Y H:i') ?></td>
                    <td>
                        <?php if ($l['channel'] === 'whatsapp'): ?>
                        <span class="badge bg-success-subtle text-success border border-success-subtle">
                            <i class="fa fa-brands fa-whatsapp me-1"></i>WhatsApp
                        </span>
                        <?php elseif ($l['channel'] === 'email'): ?>
                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle">
                            <i class="fa fa-envelope me-1"></i>Email
                        </span>
                        <?php else: ?>
                        <span class="badge bg-info-subtle text-info border border-info-subtle">
                            <i class="fa fa-comment-sms me-1"></i>SMS
                        </span>
                        <?php endif; ?>
                    </td>
                    <td class="font-monospace small"><?= e($l['recipient']) ?></td>
                    <td>
                        <div style="max-width:300px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"
                             title="<?= e($l['content']) ?>">
                            <?= e($l['content']) ?>
                        </div>
                    </td>
                    <td class="text-muted small">
                        <?= ($l['ref_type'] ?? '') ? e($l['ref_type']) . (($l['ref_id'] ?? 0) ? ' #' . $l['ref_id'] : '') : '—' ?>
                    </td>
                    <td>
                        <span class="badge bg-<?= ($l['status'] ?? '') === 'sent' ? 'success' : 'danger' ?>">
                            <?= ucfirst($l['status'] ?? 'unknown') ?>
                        </span>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <!-- Pagination -->
        <?php if ($logTotal > $logPer):
            $logPages = (int)ceil($logTotal / $logPer);
        ?>
        <div class="card-footer bg-white border-top d-flex align-items-center justify-content-between py-2 px-3">
            <small class="text-muted">
                Showing <?= number_format($logOffset + 1) ?>–<?= number_format(min($logOffset + $logPer, $logTotal)) ?>
                of <?= number_format($logTotal) ?>
            </small>
            <div class="d-flex gap-1">
                <?php if ($logPage > 1): ?>
                <a href="?tab=log&lpage=<?= $logPage - 1 ?>" class="btn btn-sm btn-outline-secondary"><i class="fa fa-chevron-left"></i></a>
                <?php endif; ?>
                <?php for ($p = max(1, $logPage - 2); $p <= min($logPages, $logPage + 2); $p++): ?>
                <a href="?tab=log&lpage=<?= $p ?>" class="btn btn-sm <?= $p === $logPage ? 'btn-primary' : 'btn-outline-secondary' ?>"><?= $p ?></a>
                <?php endfor; ?>
                <?php if ($logPage < $logPages): ?>
                <a href="?tab=log&lpage=<?= $logPage + 1 ?>" class="btn btn-sm btn-outline-secondary"><i class="fa fa-chevron-right"></i></a>
                <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    <?php endif; ?>
    </div>
</div>

<?php endif; ?>
</div><!-- /tab-content -->

<?php $extraJs = <<<'JS'
<script>
// Test SMS
document.getElementById('btnTestSms')?.addEventListener('click', function() {
    const phone  = document.getElementById('testSmsPhone').value.trim();
    const result = document.getElementById('testSmsResult');
    if (!phone) { result.innerHTML = '<span class="text-danger">Enter a phone number.</span>'; return; }
    this.disabled = true;
    result.innerHTML = '<i class="fa fa-spinner fa-spin me-1"></i>Sending...';
    fetch('', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: new URLSearchParams({action: 'test_sms', phone})
    })
    .then(r => r.json())
    .then(d => {
        result.innerHTML = d.ok
            ? '<span class="text-success"><i class="fa fa-check-circle me-1"></i>Sent successfully!</span>'
            : '<span class="text-danger"><i class="fa fa-times-circle me-1"></i>' + (d.error || 'Failed') + '</span>';
    })
    .catch(() => { result.innerHTML = '<span class="text-danger">Request failed.</span>'; })
    .finally(() => { this.disabled = false; });
});

// Test WhatsApp
document.getElementById('btnTestWa')?.addEventListener('click', function() {
    const phone  = document.getElementById('testWaPhone').value.trim();
    const result = document.getElementById('testWaResult');
    if (!phone) { result.innerHTML = '<span class="text-danger">Enter a phone number.</span>'; return; }
    this.disabled = true;
    result.innerHTML = '<i class="fa fa-spinner fa-spin me-1"></i>Sending...';
    fetch('', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: new URLSearchParams({action: 'test_whatsapp', phone})
    })
    .then(r => r.json())
    .then(d => {
        result.innerHTML = d.ok
            ? '<span class="text-success"><i class="fa fa-check-circle me-1"></i>Sent successfully!</span>'
            : '<span class="text-danger"><i class="fa fa-times-circle me-1"></i>' + (d.error || 'Failed') + '</span>';
    })
    .catch(() => { result.innerHTML = '<span class="text-danger">Request failed.</span>'; })
    .finally(() => { this.disabled = false; });
});

// Test Email
document.getElementById('btnTestEmail')?.addEventListener('click', function() {
    const email  = document.getElementById('testEmailAddr').value.trim();
    const result = document.getElementById('testEmailResult');
    if (!email) { result.innerHTML = '<span class="text-danger">Enter an email address.</span>'; return; }
    this.disabled = true;
    result.innerHTML = '<i class="fa fa-spinner fa-spin me-1"></i>Sending...';
    fetch('', {
        method: 'POST',
        headers: {'Content-Type': 'application/x-www-form-urlencoded'},
        body: new URLSearchParams({action: 'test_email', email})
    })
    .then(r => r.json())
    .then(d => {
        result.innerHTML = d.ok
            ? '<span class="text-success"><i class="fa fa-check-circle me-1"></i>Sent! Check your inbox.</span>'
            : '<span class="text-danger"><i class="fa fa-times-circle me-1"></i>' + (d.error || 'Failed') + '</span>';
    })
    .catch(() => { result.innerHTML = '<span class="text-danger">Request failed.</span>'; })
    .finally(() => { this.disabled = false; });
});
</script>
JS;
?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
