<?php
/**
 * Client portal: Messages. What the team has sent the customer through the
 * system, newest first. Opening the page marks them read.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/includes/portal.php';
requireClientLogin();
$cl  = clientAuth();
$cid = (int)$cl['id'];
$db  = getDB();

// sent_by is the sender's name as written when the message was sent.
$msgs = cpRows($db, "SELECT n.*, n.sent_by AS sender FROM client_notices n
                      WHERE n.client_id = ? ORDER BY n.created_at DESC, n.id DESC LIMIT 200", [$cid]);
$wa   = cpWhatsApp();

$pageTitle = 'Messages';
$pageSub   = 'Updates and notes from our team.';
$cpNav     = 'notices';
include __DIR__ . '/includes/header.php';
?>

<?php if (!$msgs): ?>
<section class="cp-card"><div class="cp-empty t-rose" style="padding:56px 20px"><div class="ic"><i class="fa fa-envelope-open"></i></div>
    <h4>No messages</h4><p>When our team sends you an update, it appears here.</p>
    <?php if ($wa !== ''): ?><a class="cp-btn wa" target="_blank" rel="noopener" href="https://wa.me/<?= e($wa) ?>"><i class="fab fa-whatsapp"></i>Message us on WhatsApp</a><?php endif; ?>
</div></section>
<?php else: ?>
<div class="cp-stack">
    <?php foreach ($msgs as $m): $new = (int)$m['is_read'] === 0; ?>
    <section class="cp-card" style="<?= $new ? 'border-color:#fbcfe8;box-shadow:0 8px 24px rgba(219,39,119,.1)' : '' ?>">
        <div class="cp-card-h t-<?= $new ? 'pink' : 'slate' ?>">
            <span class="ic"><i class="fa <?= $new ? 'fa-envelope' : 'fa-envelope-open' ?>"></i></span>
            <div><h3><?= e($m['subject'] ?: 'Message') ?></h3><p><?= e($m['sender'] ?: getSetting('company_name', 'Our team')) ?> · <?= e(cpDate($m['created_at'], 'D j M Y, g:ia')) ?></p></div>
            <?php if ($new): ?><span class="more"><span class="cp-chip solid t-pink">New</span></span><?php endif; ?>
        </div>
        <div class="cp-card-b" style="font-size:14px;line-height:1.7;color:#334155"><?= nl2br(e((string)$m['message'])) ?></div>
    </section>
    <?php endforeach; ?>
</div>
<?php endif; ?>

<?php
// Read now that they have been shown.
try { $db->prepare("UPDATE client_notices SET is_read = 1 WHERE client_id = ? AND is_read = 0")->execute([$cid]); } catch (\Throwable $_) {}
include __DIR__ . '/includes/footer.php';
