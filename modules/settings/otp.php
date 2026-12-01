<?php
/**
 * Sign-in codes — the page that decides whether the door asks for one.
 *
 * Everything dangerous about this feature is a setting on this page, which is
 * why it is one page rather than a card buried in Settings: switching codes on
 * without a working way to deliver them locks every person in the company out
 * of their own system at the same moment, and the person who would fix that is
 * also locked out.
 *
 * So the page is built around not letting that happen:
 *
 *   · codes are off until somebody deliberately turns them on;
 *   · the switch sits next to a live test that actually sends one, and the
 *     page says plainly that it should be used first;
 *   · the setup code — the key under the mat — is on by default, opens
 *     administrator accounts only, and is nagged about in red until it is
 *     turned off.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../includes/otp.php';
require_once __DIR__ . '/../../includes/sms.php';
require_once __DIR__ . '/../../includes/whatsapp.php';
requireLogin();
requireRole(['super_admin', 'admin']);

$db        = getDB();
$pageTitle = 'Sign-in Codes';
$errors    = [];
$showCode  = '';          // a freshly made setup code, shown once and never stored

otpSchema($db);

$put = $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES (?,?)
                     ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)");

/* ── Actions ─────────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'save') {
        $wantOn = isset($_POST['enabled']);
        $chans  = [
            'otp_channel_email'    => isset($_POST['ch_email']),
            'otp_channel_sms'      => isset($_POST['ch_sms']),
            'otp_channel_whatsapp' => isset($_POST['ch_whatsapp']),
        ];

        // Turning it on with nothing to send through is the one mistake that
        // cannot be undone from inside the system. It is refused rather than
        // warned about.
        if ($wantOn && !array_filter($chans)) {
            $errors[] = 'Choose at least one way to send a code before switching codes on. '
                      . 'With none chosen, nobody could sign in — including you.';
        } else {
            foreach ($chans as $k => $v) $put->execute([$k, $v ? '1' : '0']);
            $put->execute(['otp_enabled',     $wantOn ? '1' : '0']);
            $put->execute(['otp_for_staff',   isset($_POST['for_staff'])   ? '1' : '0']);
            $put->execute(['otp_for_clients', isset($_POST['for_clients']) ? '1' : '0']);
            logActivity('update', 'settings', null,
                'Sign-in codes ' . ($wantOn ? 'switched ON' : 'switched OFF')
                . ' (' . implode(', ', array_keys(array_filter($chans))) . ')');
            setFlash('success', $wantOn ? 'Sign-in codes are on.' : 'Sign-in codes are off.');
            redirect(BASE_URL . '/modules/settings/otp.php');
        }
    }

    if ($action === 'add_dest') {
        $kind  = ($_POST['kind'] ?? '') === 'phone' ? 'phone' : 'email';
        $raw   = trim((string)($_POST['value'] ?? ''));
        $label = trim((string)($_POST['label'] ?? ''));
        $scope = ($_POST['scope'] ?? 'admins');

        $value = '';
        if ($kind === 'email') {
            $value = strtolower($raw);
            if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
                $errors[] = 'That is not an email address we can send to.';
                $value = '';
            }
        } else {
            $value = otpPhone($raw);
            if ($value === '') $errors[] = 'That is not a phone number we can send to.';
        }

        $subjectId = null;
        if ($scope === 'user' || $scope === 'client') {
            $subjectId = (int)($_POST['subject_id'] ?? 0);
            if ($subjectId <= 0) {
                $errors[] = 'Choose the person this address belongs to.';
                $value = '';
            }
        } else {
            $scope = 'admins';
        }

        if ($value !== '' && !$errors) {
            try {
                $db->prepare("INSERT INTO otp_destinations (kind, value, label, scope, subject_id, created_by)
                              VALUES (?,?,?,?,?,?)
                              ON DUPLICATE KEY UPDATE label = VALUES(label), active = 1")
                   ->execute([$kind, $value, $label ?: null, $scope, $subjectId,
                              (int)(authUser()['id'] ?? 0)]);
                logActivity('create', 'otp_destinations', null,
                    'Added a sign-in code destination: ' . otpMask($value, $kind) . ' (' . $scope . ')');
                setFlash('success', 'Added. Codes will also go to ' . otpMask($value, $kind) . '.');
                redirect(BASE_URL . '/modules/settings/otp.php');
            } catch (\Throwable $e) {
                $errors[] = 'That could not be saved: ' . $e->getMessage();
            }
        }
    }

    if ($action === 'toggle_dest' || $action === 'delete_dest') {
        $id = (int)($_POST['dest_id'] ?? 0);
        try {
            if ($action === 'delete_dest') {
                $db->prepare("DELETE FROM otp_destinations WHERE id = ?")->execute([$id]);
                setFlash('success', 'Destination removed.');
            } else {
                $db->prepare("UPDATE otp_destinations SET active = 1 - active WHERE id = ?")->execute([$id]);
            }
            logActivity('update', 'otp_destinations', $id, 'Sign-in code destination changed.');
        } catch (\Throwable $e) { $errors[] = $e->getMessage(); }
        redirect(BASE_URL . '/modules/settings/otp.php');
    }

    if ($action === 'bootstrap') {
        $mode = (string)($_POST['mode'] ?? '');
        if ($mode === 'off') {
            $put->execute(['otp_bootstrap_enabled', '0']);
            logActivity('update', 'settings', null, 'The sign-in setup code was switched off.');
            setFlash('success', 'The setup code is off. Codes now have to be delivered.');
            redirect(BASE_URL . '/modules/settings/otp.php');
        }
        if ($mode === 'on') {
            $put->execute(['otp_bootstrap_enabled', '1']);
            logActivity('update', 'settings', null, 'The sign-in setup code was switched back on.');
            setFlash('success', 'The setup code is on again.');
            redirect(BASE_URL . '/modules/settings/otp.php');
        }
        if ($mode === 'set') {
            $code = preg_replace('/\D/', '', (string)($_POST['code'] ?? ''));
            if ($code === '') {
                // Made here rather than typed, because a code somebody chooses
                // is a code somebody can guess.
                $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            }
            if (strlen($code) < 6) {
                $errors[] = 'A setup code needs at least 6 digits.';
            } elseif (preg_match('/^(\d)\1+$/', $code) || in_array($code, ['123456', '654321'], true)) {
                $errors[] = 'That code is one of the first anybody would try. Use another, or '
                          . 'leave the box empty and one will be made for you.';
            } elseif (otpBootstrapSet($db, $code)) {
                $put->execute(['otp_bootstrap_enabled', '1']);
                $showCode = $code;     // shown once, on this response only
                logActivity('update', 'settings', null,
                    'A new sign-in setup code was set. The code itself is not recorded.');
            } else {
                $errors[] = 'That code could not be saved.';
            }
        }
    }

    if ($action === 'test') {
        $to   = trim((string)($_POST['to'] ?? ''));
        $kind = str_contains($to, '@') ? 'email' : 'phone';
        $me   = authUser();
        if ($to === '') {
            $errors[] = 'Put an address or a number in to test with.';
        } else {
            $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
            $dest = [['kind' => $kind,
                      'value' => $kind === 'email' ? $to : otpPhone($to),
                      'label' => 'test', 'masked' => otpMask($to, $kind)]];
            if ($dest[0]['value'] === '') {
                $errors[] = 'That is not an address or number we can send to.';
            } else {
                $sent = otpDeliver($db, $code, (string)($me['name'] ?? 'there'), $dest,
                                   otpChannels(), 'user', (int)($me['id'] ?? 0));
                if ($sent) {
                    setFlash('success', 'A test code went to ' . otpMask($to, $kind)
                           . '. If it arrives, codes are safe to switch on.');
                } else {
                    $errors[] = 'Nothing got through to ' . otpMask($to, $kind)
                              . '. Check the email and SMS settings before switching codes on.';
                }
                if ($sent) redirect(BASE_URL . '/modules/settings/otp.php');
            }
        }
    }
}

/* ── What is on file ─────────────────────────────────────────────────────── */
$on        = otpEnabled();
$forStaff  = getSetting('otp_for_staff', '1') === '1';
$forClient = getSetting('otp_for_clients', '1') === '1';
$chEmail   = getSetting('otp_channel_email', '1') === '1';
$chSms     = getSetting('otp_channel_sms', '1') === '1';
$chWa      = getSetting('otp_channel_whatsapp', '0') === '1';
$bootOn    = otpBootstrapEnabled();
$bootSet   = getSetting('otp_bootstrap_hash', '') !== '';
$bootUsed  = getSetting('otp_bootstrap_used_at', '');

$dests = $db->query("SELECT * FROM otp_destinations ORDER BY scope, kind, id")
            ->fetchAll(PDO::FETCH_ASSOC) ?: [];

/* Whose codes the extra destinations are copied to. Named rather than implied:
   "the super administrator" is an abstraction until you can see it is Amina. */
$tops = [];
try {
    $tops = $db->query("SELECT id, name, username FROM users
                         WHERE role = 'super_admin' AND status = 'active'
                      ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (\Throwable $e) { $tops = []; }

/* Who could not be sent a code at all. Everybody is reached at the address and
   number on their own staff record, so a record with neither is a person who
   cannot sign in the moment codes are switched on. Better seen here than
   discovered on Monday morning. */
$needEmail = $chEmail;
$needPhone = $chSms || $chWa;
$unreachable = $missingPhone = $missingEmail = [];
try {
    $staff = $db->query("SELECT id, name, username, role, email, phone
                           FROM users WHERE status = 'active'
                       ORDER BY role, name")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($staff as $u) {
        $hasEmail = trim((string)($u['email'] ?? '')) !== '';
        $hasPhone = otpPhone((string)($u['phone'] ?? '')) !== '';
        $reach = ($needEmail && $hasEmail) || ($needPhone && $hasPhone);
        if (!$reach) { $unreachable[] = $u; continue; }
        if ($needEmail && !$hasEmail) $missingEmail[] = $u;
        if ($needPhone && !$hasPhone) $missingPhone[] = $u;
    }
} catch (\Throwable $e) { /* the panel simply does not appear */ }

$mailOk = getSetting('smtp_host', '') !== '' || getSetting('mail_from', '') !== '';
$smsOk  = shanfixConfigured();
$waOk   = whatsappEnabled();

include __DIR__ . '/../../includes/header.php';
?>

<div class="container-fluid px-0">
    <div class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-3">
        <div>
            <h4 class="mb-1"><i class="fa fa-shield-halved me-2 text-primary"></i>Sign-in Codes</h4>
            <div class="text-muted small">
                A one-time code at the door, so a stolen password is not a stolen account.
            </div>
        </div>
        <a class="btn btn-outline-secondary btn-sm" href="<?= BASE_URL ?>/modules/settings/index.php">
            <i class="fa fa-arrow-left me-1"></i>Back to Settings
        </a>
    </div>

    <?php if ($errors): ?>
    <div class="alert alert-danger py-2">
        <?php foreach ($errors as $e): ?><div><i class="fa fa-circle-exclamation me-1"></i><?= e($e) ?></div><?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if ($showCode !== ''): ?>
    <div class="alert alert-warning">
        <div class="fw-semibold mb-2"><i class="fa fa-key me-1"></i>Your setup code is</div>
        <div class="display-6 fw-bold font-monospace mb-2" style="letter-spacing:10px"><?= e($showCode) ?></div>
        <div class="small mb-0">
            Write it down now — it is stored scrambled and this is the only time it can be shown.
            It opens <strong>administrator accounts only</strong>, and only in place of a code that
            could not be delivered. Turn it off once codes are arriving properly.
        </div>
    </div>
    <?php endif; ?>

    <?php if ($on && $bootOn): ?>
    <div class="alert alert-danger py-2 small d-flex align-items-start gap-2">
        <i class="fa fa-triangle-exclamation mt-1"></i>
        <div>
            <strong>The setup code is still on.</strong>
            Anybody who knows it and an administrator's password can sign in without a sent code.
            It is here so you can get in and configure this page; once a real code reaches you,
            switch it off below.
            <?php if ($bootUsed): ?><br>Last used <?= e($bootUsed) ?>.<?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

    <?php if (!$on): ?>
    <div class="alert alert-info py-2 small">
        <i class="fa fa-circle-info me-1"></i>
        Codes are <strong>off</strong>. Nobody is being asked for one. Send yourself a test below
        before switching them on — if a code cannot be delivered, switching this on locks out
        every person in the company at once.
    </div>
    <?php endif; ?>

    <div class="row g-4">
        <!-- ── The switch ──────────────────────────────────────────────── -->
        <div class="col-lg-5">
            <form method="POST">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="save">
                <div class="card mb-4">
                    <div class="card-header"><i class="fa fa-toggle-on me-2"></i>Ask for a code</div>
                    <div class="card-body">
                        <div class="form-check form-switch mb-3">
                            <input type="checkbox" name="enabled" id="otpOn" class="form-check-input"
                                   value="1" <?= $on ? 'checked' : '' ?>>
                            <label class="form-check-label fw-semibold" for="otpOn">
                                Require a code to sign in
                            </label>
                        </div>
                        <div class="row g-2 mb-3">
                            <div class="col-sm-6">
                                <div class="form-check">
                                    <input type="checkbox" name="for_staff" id="otpStaff" class="form-check-input"
                                           value="1" <?= $forStaff ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="otpStaff">Staff</label>
                                </div>
                            </div>
                            <div class="col-sm-6">
                                <div class="form-check">
                                    <input type="checkbox" name="for_clients" id="otpClients" class="form-check-input"
                                           value="1" <?= $forClient ? 'checked' : '' ?>>
                                    <label class="form-check-label" for="otpClients">Customers</label>
                                </div>
                            </div>
                        </div>

                        <label class="form-label fw-semibold mb-2">Send a code by</label>
                        <?php foreach ([
                            ['ch_email',    'Email',    $chEmail, $mailOk, 'Settings → Email'],
                            ['ch_sms',      'SMS',      $chSms,   $smsOk,  'Settings → Messaging'],
                            ['ch_whatsapp', 'WhatsApp', $chWa,    $waOk,   'WhatsApp Setup'],
                        ] as [$nm, $label, $isOn, $ready, $where]): ?>
                        <div class="form-check d-flex align-items-center gap-2 mb-2">
                            <input type="checkbox" name="<?= $nm ?>" id="otp<?= $nm ?>" class="form-check-input mt-0"
                                   value="1" <?= $isOn ? 'checked' : '' ?>>
                            <label class="form-check-label flex-grow-1" for="otp<?= $nm ?>"><?= $label ?></label>
                            <?php if ($ready): ?>
                                <span class="badge bg-success-subtle text-success border border-success-subtle">ready</span>
                            <?php else: ?>
                                <span class="badge bg-warning-subtle text-warning border border-warning-subtle"
                                      title="Set it up under <?= e($where) ?>">not set up</span>
                            <?php endif; ?>
                        </div>
                        <?php endforeach; ?>

                        <div class="form-text mt-2 mb-0">
                            A code goes out by every channel ticked, to every destination on file,
                            at once. Whichever arrives first is the one they type.
                        </div>
                    </div>
                </div>
                <button class="btn btn-primary w-100 mb-4"><i class="fa fa-floppy-disk me-1"></i>Save</button>
            </form>

            <div class="card mb-4">
                <div class="card-header"><i class="fa fa-paper-plane me-2"></i>Send a test code</div>
                <div class="card-body">
                    <form method="POST" class="d-flex gap-2 flex-wrap">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="test">
                        <input type="text" name="to" class="form-control form-control-sm flex-grow-1"
                               placeholder="an email address or a phone number" style="min-width:180px">
                        <button class="btn btn-sm btn-outline-primary">Send</button>
                    </form>
                    <div class="form-text mb-0">
                        Goes out through whichever channels are ticked above, exactly as a real one
                        would. Do this before switching codes on.
                    </div>
                </div>
            </div>

            <!-- ── The key under the mat ───────────────────────────────── -->
            <div class="card border-warning">
                <div class="card-header bg-warning-subtle">
                    <i class="fa fa-key me-2"></i>Setup code
                    <span class="badge <?= $bootOn ? 'bg-danger' : 'bg-secondary' ?> ms-2">
                        <?= $bootOn ? 'ON' : 'off' ?>
                    </span>
                </div>
                <div class="card-body">
                    <p class="small text-muted">
                        A fixed code that is not sent anywhere, for signing in the very first time —
                        before there is any way to deliver a real one. It opens
                        <strong>super-admin, admin and general-manager accounts only</strong>, it still
                        needs that account's password, and every use is written to the activity log.
                    </p>
                    <?php if (!$bootSet): ?>
                    <div class="alert alert-secondary py-2 small">No setup code has been set yet.</div>
                    <?php endif; ?>

                    <form method="POST" class="mb-3">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="bootstrap">
                        <input type="hidden" name="mode" value="set">
                        <label class="form-label small fw-semibold mb-1">
                            <?= $bootSet ? 'Replace it with' : 'Set it to' ?>
                        </label>
                        <div class="input-group input-group-sm">
                            <input type="text" name="code" class="form-control font-monospace"
                                   inputmode="numeric" maxlength="10"
                                   placeholder="leave empty and one will be made for you">
                            <button class="btn btn-outline-warning"><?= $bootSet ? 'Replace' : 'Set' ?></button>
                        </div>
                        <div class="form-text">Six to ten digits. Shown once, then stored scrambled.</div>
                    </form>

                    <?php if ($bootSet): ?>
                    <form method="POST" data-confirm="<?= $bootOn
                            ? 'Switch the setup code off? Make sure a real code reaches you first — otherwise nobody can sign in.'
                            : 'Switch the setup code back on?' ?>">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="bootstrap">
                        <input type="hidden" name="mode" value="<?= $bootOn ? 'off' : 'on' ?>">
                        <button class="btn btn-sm <?= $bootOn ? 'btn-success' : 'btn-outline-secondary' ?> w-100">
                            <i class="fa fa-<?= $bootOn ? 'lock' : 'lock-open' ?> me-1"></i>
                            <?= $bootOn ? 'Switch the setup code off' : 'Switch the setup code on' ?>
                        </button>
                    </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>

        <!-- ── Where codes go ──────────────────────────────────────────── -->
        <div class="col-lg-7">
            <div class="card mb-4">
                <div class="card-header"><i class="fa fa-inbox me-2"></i>Where codes go</div>
                <div class="card-body">
                    <div class="alert alert-secondary py-2 small">
                        <i class="fa fa-circle-info me-1"></i>
                        <strong>Everybody is reached at the email address and phone number on their
                        own staff record</strong> — the ones entered under Users &amp; Roles. That
                        happens by itself and needs nothing here.
                        <hr class="my-2">
                        What you add below goes to the <strong>super administrator</strong> only, and
                        goes <em>as well</em> as their own: a second address they read, a shared
                        mailbox, the number of a phone that stays in the office. It is deliberately
                        the one account that can have this — a code that also lands somewhere else
                        is a code somebody other than the account holder can use.
                    </div>
                    <?php if ($tops): ?>
                    <div class="small text-muted mb-3">
                        <i class="fa fa-user-shield me-1"></i>
                        That is
                        <?php foreach ($tops as $i => $t): ?><strong><?= e((string)$t['name']) ?></strong>
                            <span class="font-monospace">(<?= e((string)$t['username']) ?>)</span><?= $i < count($tops) - 2 ? ', ' : ($i === count($tops) - 2 ? ' and ' : '') ?><?php endforeach; ?>.
                    </div>
                    <?php else: ?>
                    <div class="alert alert-warning py-2 small">
                        <i class="fa fa-triangle-exclamation me-1"></i>
                        <strong>No account has the super-administrator role</strong>, so anything added
                        below will not be sent anywhere. Give the top account that role under
                        Users &amp; Roles first.
                    </div>
                    <?php endif; ?>

                    <?php if (!$dests): ?>
                    <div class="text-muted small mb-3">Nothing added yet.</div>
                    <?php else: ?>
                    <div class="table-responsive mb-3">
                        <table class="table table-sm align-middle mb-0">
                            <thead>
                                <tr class="small text-muted">
                                    <th>Goes to</th><th>For</th><th>Note</th><th class="text-end">—</th>
                                </tr>
                            </thead>
                            <tbody>
                            <?php foreach ($dests as $d):
                                $who = $d['scope'] === 'admins' ? 'The super administrator' : null;
                                if ($who === null) {
                                    try {
                                        $t = $d['scope'] === 'user' ? 'users' : 'clients';
                                        $q = $db->prepare("SELECT name FROM {$t} WHERE id = ? LIMIT 1");
                                        $q->execute([(int)$d['subject_id']]);
                                        $who = (string)($q->fetchColumn() ?: ('#' . (int)$d['subject_id']));
                                    } catch (\Throwable $_) { $who = '#' . (int)$d['subject_id']; }
                                }
                            ?>
                                <tr class="<?= (int)$d['active'] === 1 ? '' : 'opacity-50' ?>">
                                    <td>
                                        <i class="fa fa-<?= $d['kind'] === 'email' ? 'envelope' : 'mobile-screen' ?> me-1 text-muted"></i>
                                        <span class="font-monospace small"><?= e((string)$d['value']) ?></span>
                                    </td>
                                    <td class="small"><?= e($who) ?></td>
                                    <td class="small text-muted"><?= e((string)($d['label'] ?? '')) ?></td>
                                    <td class="text-end text-nowrap">
                                        <form method="POST" class="d-inline">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="toggle_dest">
                                            <input type="hidden" name="dest_id" value="<?= (int)$d['id'] ?>">
                                            <button class="btn btn-sm btn-outline-secondary"
                                                    title="<?= (int)$d['active'] === 1 ? 'Stop sending here' : 'Send here again' ?>">
                                                <i class="fa fa-<?= (int)$d['active'] === 1 ? 'pause' : 'play' ?>"></i>
                                            </button>
                                        </form>
                                        <form method="POST" class="d-inline" data-confirm="Remove this destination?">
                                            <?= csrfField() ?>
                                            <input type="hidden" name="action" value="delete_dest">
                                            <input type="hidden" name="dest_id" value="<?= (int)$d['id'] ?>">
                                            <button class="btn btn-sm btn-outline-danger"><i class="fa fa-trash"></i></button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>

                    <form method="POST" class="border-top pt-3">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="add_dest">
                        <div class="row g-2 align-items-end">
                            <div class="col-md-3">
                                <label class="form-label small mb-1 fw-semibold">What</label>
                                <select name="kind" class="form-select form-select-sm" id="otpKind">
                                    <option value="email">Email address</option>
                                    <option value="phone">Phone number</option>
                                </select>
                            </div>
                            <div class="col-md-4">
                                <label class="form-label small mb-1 fw-semibold">Address or number</label>
                                <input type="text" name="value" class="form-control form-control-sm"
                                       id="otpValue" placeholder="name@example.com" required>
                            </div>
                            <div class="col-md-3">
                                <label class="form-label small mb-1">Note <span class="text-muted">(optional)</span></label>
                                <input type="text" name="label" class="form-control form-control-sm"
                                       maxlength="120" placeholder="e.g. office line">
                            </div>
                            <div class="col-md-2">
                                <button class="btn btn-sm btn-success w-100"><i class="fa fa-plus me-1"></i>Add</button>
                            </div>
                            <div class="col-12">
                                <input type="hidden" name="scope" value="admins">
                                <div class="form-text mb-0">
                                    Added here, it receives a copy of the super administrator's
                                    sign-in codes. It has no effect on anybody else's.
                                </div>
                            </div>
                        </div>
                    </form>
                </div>
            </div>

            <?php /* The staff who cannot be reached. Everybody is sent their code at
                     their own record, so a record with nothing on it is a person who
                     cannot sign in the day this is switched on -- and whoever switches
                     it on is the last person who would notice, because their own
                     record is certainly filled in. */ ?>
            <div class="card mb-4">
                <div class="card-header d-flex align-items-center justify-content-between">
                    <span><i class="fa fa-address-card me-2"></i>Can everybody be reached?</span>
                    <?php if (!$unreachable && !$missingPhone && !$missingEmail): ?>
                        <span class="badge bg-success">Everyone</span>
                    <?php elseif ($unreachable): ?>
                        <span class="badge bg-danger"><?= count($unreachable) ?> cannot</span>
                    <?php else: ?>
                        <span class="badge bg-warning text-dark">Some gaps</span>
                    <?php endif; ?>
                </div>
                <div class="card-body">
                    <?php if ($unreachable): ?>
                    <div class="alert alert-danger py-2 small">
                        <i class="fa fa-circle-exclamation me-1"></i>
                        <strong><?= count($unreachable) ?></strong>
                        <?= count($unreachable) === 1 ? 'person has' : 'people have' ?>
                        nothing on their record that the channels above can reach.
                        <?= count($unreachable) === 1 ? 'They' : 'They' ?> will not be able to sign
                        in at all once codes are on. Fill in an email address or a phone number
                        under Users &amp; Roles first.
                    </div>
                    <div class="table-responsive mb-3">
                        <table class="table table-sm align-middle mb-0">
                            <thead><tr class="small text-muted"><th>Who</th><th>Role</th><th>On file</th></tr></thead>
                            <tbody>
                            <?php foreach ($unreachable as $u): ?>
                                <tr>
                                    <td class="small">
                                        <?= e((string)$u['name']) ?>
                                        <span class="text-muted font-monospace">(<?= e((string)$u['username']) ?>)</span>
                                    </td>
                                    <td class="small text-muted"><?= e(str_replace('_', ' ', (string)$u['role'])) ?></td>
                                    <td class="small text-danger">nothing</td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php endif; ?>

                    <?php if ($missingPhone || $missingEmail): ?>
                    <div class="small text-muted mb-2">
                        <?php if ($missingPhone): ?>
                        <div class="mb-1">
                            <i class="fa fa-mobile-screen me-1"></i>
                            <strong><?= count($missingPhone) ?></strong>
                            <?= count($missingPhone) === 1 ? 'person has' : 'people have' ?>
                            no phone number, so no text or WhatsApp can reach them — they will
                            depend on email alone.
                        </div>
                        <?php endif; ?>
                        <?php if ($missingEmail): ?>
                        <div>
                            <i class="fa fa-envelope me-1"></i>
                            <strong><?= count($missingEmail) ?></strong>
                            <?= count($missingEmail) === 1 ? 'person has' : 'people have' ?>
                            no email address, so they will depend on their phone alone.
                        </div>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>

                    <?php if (!$unreachable && !$missingPhone && !$missingEmail): ?>
                    <div class="small text-muted mb-2">
                        <i class="fa fa-circle-check me-1 text-success"></i>
                        Every active member of staff has what the channels above need. Codes can
                        be switched on without stranding anybody.
                    </div>
                    <?php endif; ?>

                    <a class="btn btn-sm btn-outline-secondary" href="<?= BASE_URL ?>/modules/users/index.php">
                        <i class="fa fa-users-gear me-1"></i>Open Users &amp; Roles
                    </a>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><i class="fa fa-circle-question me-2"></i>What changes when this is on</div>
                <div class="card-body small">
                    <ul class="mb-0" style="line-height:1.85">
                        <li>Everyone — staff and customers — types a <?= OTP_LENGTH ?>-digit code after
                            their password. The code lasts <?= OTP_TTL_MINUTES ?> minutes and
                            <?= OTP_MAX_TRIES ?> wrong guesses spend it.</li>
                        <li><strong>Each person is sent their code at the email address and phone
                            number on their own staff record</strong>, as entered under Users &amp;
                            Roles. Only the super administrator can have further addresses or
                            numbers added, above.</li>
                        <li><strong>“Remember me” stops signing people in.</strong> It turns a cookie into
                            a full session with no password and no code, which is a sign-in that
                            cannot be verified. It still fills the username in on the form.</li>
                        <li>A customer finishing registration is let straight in — the code they just
                            typed to confirm their address is the same proof, asked seconds earlier.</li>
                        <li>Codes are never written to the email or SMS logs; only that one was sent,
                            to whom, and whether it arrived.</li>
                    </ul>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
/* The placeholder follows what is being added, so the field says what it wants. */
(function () {
    var kind = document.getElementById('otpKind');
    var val  = document.getElementById('otpValue');
    if (!kind || !val) return;
    kind.addEventListener('change', function () {
        val.placeholder = kind.value === 'phone' ? '07XX XXX XXX' : 'name@example.com';
        val.type = 'text';
    });
}());
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
