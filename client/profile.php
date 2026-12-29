<?php
/**
 * Client portal: My profile. The customer's details as we hold them; the phone
 * number and KRA PIN they can correct themselves, and their password. The
 * e-mail address is their sign-in and is changed through the team, because it
 * is also what proves who they are.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/includes/portal.php';
require_once __DIR__ . '/../includes/sms.php';
requireClientLogin();
$cl  = clientAuth();
$cid = (int)$cl['id'];
$db  = getDB();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'details') {
        $phone = trim((string)($_POST['phone'] ?? ''));
        $kra   = strtoupper(trim((string)($_POST['kra_pin'] ?? '')));
        if ($phone !== '' && !smsNormalizePhone($phone)) {
            setFlash('error', 'That phone number does not look right.');
        } elseif ($kra !== '' && !preg_match('/^[A-Z]\d{9}[A-Z]$/', $kra)) {
            setFlash('error', 'A KRA PIN is a letter, nine digits and a letter, e.g. A012345678Z.');
        } else {
            try {
                $db->prepare("UPDATE clients SET phone = ?, kra_pin = ?, updated_at = NOW() WHERE id = ?")
                   ->execute([$phone ?: null, $kra ?: null, $cid]);
                logActivity('update', 'clients', $cid, 'Client updated their phone / KRA PIN in the client portal.');
                setFlash('success', 'Your details are saved.');
            } catch (\Throwable $e) {
                error_log('client profile: ' . $e->getMessage());
                setFlash('error', 'Your details could not be saved.');
            }
        }
    }

    if ($action === 'password') {
        $cur  = (string)($_POST['current'] ?? '');
        $new  = (string)($_POST['new'] ?? '');
        $new2 = (string)($_POST['confirm'] ?? '');
        $hash = (string)cpVal($db, "SELECT portal_password FROM clients WHERE id = ?", [$cid], '');
        if ($hash === '' || !password_verify($cur, $hash)) {
            setFlash('error', 'Your current password is not right.');
        } elseif (strlen($new) < 8) {
            setFlash('error', 'The new password needs at least 8 characters.');
        } elseif ($new !== $new2) {
            setFlash('error', 'The two new passwords do not match.');
        } else {
            $db->prepare("UPDATE clients SET portal_password = ?, updated_at = NOW() WHERE id = ?")->execute([password_hash($new, PASSWORD_DEFAULT), $cid]);
            logActivity('update', 'clients', $cid, 'Client changed their client portal password.');
            session_regenerate_id(true);
            setFlash('success', 'Your password is changed.');
        }
    }
    header('Location: ' . BASE_URL . '/client/profile.php');
    exit;
}

$c   = cpClient($db, $cid);
$mgr = cpManager($db, $cid);
$wa  = cpWhatsApp();
$cars = count(cpCars($db, $cid));

$pageTitle = 'My profile';
$pageSub   = 'Your details and your password.';
$cpNav     = 'profile';
include __DIR__ . '/includes/header.php';
?>

<section class="cp-hero dark">
    <div class="cp-hero-row">
        <div style="display:flex;align-items:center;gap:18px;flex-wrap:wrap">
            <span style="width:72px;height:72px;border-radius:22px;display:flex;align-items:center;justify-content:center;font-size:26px;font-weight:800;background:var(--cp-grad);box-shadow:0 12px 28px rgba(37,99,235,.45)"><?= e(cpInitials((string)$c['name'])) ?></span>
            <div>
                <div class="cp-hero-kick">Client since <?= e(cpDate($c['created_at'] ?? null, 'F Y') ?: '—') ?></div>
                <h2 style="margin-bottom:2px"><?= e($c['name']) ?></h2>
                <p><?= e($c['email'] ?: '') ?></p>
            </div>
        </div>
        <div class="cp-hero-stat"><span>Cars with us</span><b><?= $cars ?></b></div>
    </div>
</section>

<div class="cp-grid even">
    <section class="cp-card">
        <div class="cp-card-h t-indigo"><span class="ic"><i class="fa fa-id-badge"></i></span><div><h3>Your details</h3><p>How we reach you and invoice you</p></div></div>
        <div class="cp-card-b">
            <form method="POST" class="cp-form">
                <?= csrfField() ?><input type="hidden" name="action" value="details">
                <div class="row g-3">
                    <div class="col-12"><label>Full name</label><input type="text" class="form-control" value="<?= e($c['name']) ?>" disabled></div>
                    <div class="col-12"><label>E-mail (your sign-in)</label><input type="email" class="form-control" value="<?= e($c['email'] ?? '') ?>" disabled></div>
                    <div class="col-md-6"><label for="pfPhone">Phone</label><input type="tel" id="pfPhone" name="phone" class="form-control" value="<?= e($c['phone'] ?? '') ?>" placeholder="0712 345 678"></div>
                    <div class="col-md-6"><label for="pfKra">KRA PIN</label><input type="text" id="pfKra" name="kra_pin" class="form-control" value="<?= e($c['kra_pin'] ?? '') ?>" placeholder="A012345678Z" maxlength="11" style="text-transform:uppercase"></div>
                    <div class="col-12" style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap">
                        <span class="cp-ink-3" style="font-size:12px">To change your name or e-mail, ask the team.</span>
                        <button class="cp-btn primary"><i class="fa fa-floppy-disk"></i>Save details</button>
                    </div>
                </div>
            </form>
        </div>
    </section>

    <div class="cp-stack">
        <section class="cp-card">
            <div class="cp-card-h t-rose"><span class="ic"><i class="fa fa-lock"></i></span><div><h3>Password</h3><p><?= !empty($c['portal_last_login']) ? 'Last signed in ' . e(cpDate($c['portal_last_login'], 'j M Y, g:ia')) : 'Keep your account safe' ?></p></div></div>
            <div class="cp-card-b">
                <form method="POST" class="cp-form">
                    <?= csrfField() ?><input type="hidden" name="action" value="password">
                    <div class="row g-3">
                        <div class="col-12"><label for="pwCur">Current password</label><input type="password" id="pwCur" name="current" class="form-control" required autocomplete="current-password"></div>
                        <div class="col-md-6"><label for="pwNew">New password</label><input type="password" id="pwNew" name="new" class="form-control" required minlength="8" autocomplete="new-password"></div>
                        <div class="col-md-6"><label for="pwNew2">Repeat it</label><input type="password" id="pwNew2" name="confirm" class="form-control" required minlength="8" autocomplete="new-password"></div>
                        <div class="col-12" style="display:flex;justify-content:flex-end"><button class="cp-btn tone t-rose"><i class="fa fa-key"></i>Change password</button></div>
                    </div>
                </form>
            </div>
        </section>
        <section class="cp-card"><div class="cp-card-b">
            <div class="cp-person" style="margin-bottom:12px">
                <span class="av"><?= $mgr ? e(cpInitials($mgr['name'])) : '<i class="fa fa-headset"></i>' ?></span>
                <div><span><?= $mgr ? 'Your account manager' : 'Need help with your account?' ?></span><b><?= e($mgr['name'] ?? 'Our team') ?></b></div>
            </div>
            <?php if ($wa !== ''): ?><a class="cp-btn wa sm" target="_blank" rel="noopener" href="https://wa.me/<?= e($wa) ?>"><i class="fab fa-whatsapp"></i>WhatsApp us</a><?php endif; ?>
        </div></section>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
