<?php
/**
 * What a Customer Relations agent sees on every page while they are behind:
 * a red bar under the top bar (their lead count against the target, their
 * inactive leads, the way to fix it), and, the first time they open the system
 * on a day they have a warning, a pop-up that stays until they acknowledge it.
 *
 * Called by header.php for agents in the Sales & CRM portal. The figures are
 * kept in the session for two minutes, and dropped as soon as the agent enters
 * a lead (crmcStampCreatedBy()) or acknowledges, so the bar never argues with
 * what they have just done. Opening a page also issues today's warning if the
 * daily run has not got to them yet, so it is there from their first click.
 */
require_once __DIR__ . '/_compliance.php';

if (!function_exists('crmcBanner')) {

function crmcBanner(): void
{
    if (authRole() !== 'customer_relations') return;
    $me = authUser();
    if (!$me) return;
    $uid = (int)$me['id'];
    $db  = getDB();

    $c = $_SESSION['crmc_banner'] ?? null;
    if (!is_array($c) || (int)($c['at'] ?? 0) < time() - 120 || (int)($c['uid'] ?? 0) !== $uid) {
        try {
            crmcEnsureSchema($db);
            $agent = ['id' => $uid, 'name' => (string)$me['name'], 'created_at' => null];
            try {
                $st = $db->prepare("SELECT created_at FROM users WHERE id = ?");
                $st->execute([$uid]);
                $agent['created_at'] = $st->fetchColumn() ?: null;
            } catch (\Throwable $e) {}
            $s = crmcAgentStatus($db, $agent);
            crmcDailyFor($db, $agent, $s);
            $st = $db->prepare("SELECT kind, message, created_at FROM crm_compliance_warnings
                                 WHERE user_id = ? AND acknowledged_at IS NULL ORDER BY created_at DESC LIMIT 6");
            $st->execute([$uid]);
            $c = [
                'at' => time(), 'uid' => $uid, 's' => $s,
                'open' => $st->fetchAll(PDO::FETCH_ASSOC),
                'list' => $s['inactive'] > 0 ? crmcInactiveLeads($db, $uid, $s['inactive_days'], 5) : [],
            ];
            $_SESSION['crmc_banner'] = $c;
        } catch (\Throwable $e) {
            error_log('crmcBanner: ' . $e->getMessage());
            return;
        }
    }

    $s    = $c['s'];
    $b    = BASE_URL;
    $pct  = $s['target7'] > 0 ? min(100, (int)round($s['added7'] / $s['target7'] * 100)) : 100;
    $volBehind = $s['target7'] > 0 && $s['added7'] < $s['target7'];

    if ($s['behind']): ?>
<div class="cmp-bar" role="alert">
    <span class="cmp-bar-ic"><i class="fa fa-triangle-exclamation" aria-hidden="true"></i></span>
    <div class="cmp-bar-tx">
        <?php if ($volBehind): ?>
        <b><?= (int)$s['added7'] ?> of <?= (int)$s['target7'] ?> leads</b> entered in the last 7 days.
        Add <?= (int)$s['short7'] ?> more to reach your target.
        <?php endif; ?>
        <?php if ($s['inactive'] > 0): ?>
        <?php if ($volBehind): ?><span class="sep" aria-hidden="true"></span><?php endif; ?>
        <b><?= (int)$s['inactive'] ?> lead<?= $s['inactive'] === 1 ? '' : 's' ?></b> with no contact for <?= (int)$s['inactive_days'] ?>+ days.
        <?php endif; ?>
        <?php if ($s['overdue'] > 0): ?>
        <?php if ($volBehind || $s['inactive'] > 0): ?><span class="sep" aria-hidden="true"></span><?php endif; ?>
        <b><?= (int)$s['overdue'] ?> follow-up<?= $s['overdue'] === 1 ? '' : 's' ?></b> past <?= $s['overdue'] === 1 ? 'its' : 'their' ?> date.
        <?php endif; ?>
        <small>Management sees this in the weekly Customer Relations report.</small>
    </div>
    <?php if ($volBehind): ?>
    <span class="cmp-bar-meter" title="<?= $pct ?>% of the target"><i style="width:<?= $pct ?>%"></i></span>
    <?php endif; ?>
    <div class="cmp-bar-go">
        <?php if ($volBehind): ?><a href="<?= $b ?>/modules/crm/add_lead.php" class="cmp-btn"><i class="fa fa-user-plus"></i>Add a lead</a><?php endif; ?>
        <?php if ($s['overdue'] > 0): ?>
        <a href="<?= $b ?>/modules/crm/my_tasks.php?tab=overdue" class="cmp-btn<?= $volBehind ? ' ghost' : '' ?>"><i class="fa fa-phone"></i>Overdue follow-ups</a>
        <?php endif; ?>
        <?php if ($s['inactive'] > 0 || (!$volBehind && !$s['overdue'])): ?>
        <a href="<?= $b ?>/modules/crm/my_dashboard.php#cmp" class="cmp-btn ghost"><?= $s['inactive'] > 0 ? 'See the inactive leads' : 'My week' ?></a>
        <?php endif; ?>
    </div>
</div>
    <?php endif;

    if (!empty($c['open'])):
        $isWeekly = (bool)array_filter($c['open'], static fn($w) => $w['kind'] === 'weekly'); ?>
<div class="modal fade cmp-modal" id="cmpModal" tabindex="-1" data-bs-backdrop="static" data-bs-keyboard="false" aria-labelledby="cmpModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="cmp-modal-hero">
                <span class="cmp-modal-ic"><i class="fa fa-bell" aria-hidden="true"></i></span>
                <h5 id="cmpModalTitle"><?= $isWeekly ? 'Your weekly result is in' : 'Your activity check for today' ?></h5>
                <p>This is recorded, and management sees it in the weekly report.</p>
            </div>
            <div class="modal-body">
                <?php if ($s['target7'] > 0): ?>
                <div class="cmp-modal-meter">
                    <div class="d-flex justify-content-between"><span>Leads in the last 7 days</span><b><?= (int)$s['added7'] ?> / <?= (int)$s['target7'] ?></b></div>
                    <span class="cmp-bar-meter wide"><i style="width:<?= $pct ?>%"></i></span>
                </div>
                <?php endif; ?>
                <ul class="cmp-modal-list">
                    <?php foreach ($c['open'] as $w): ?>
                    <li><i class="fa <?= ['inactive' => 'fa-snowflake', 'weekly' => 'fa-calendar-week', 'overdue' => 'fa-phone-slash'][$w['kind']] ?? 'fa-user-plus' ?>" aria-hidden="true"></i><?= e($w['message']) ?></li>
                    <?php endforeach; ?>
                </ul>
                <?php if (!empty($c['list'])): ?>
                <div class="cmp-modal-leads">
                    <div class="cmp-modal-k">Call these first</div>
                    <?php foreach ($c['list'] as $l): ?>
                    <a href="<?= $b ?>/modules/crm/view_lead.php?id=<?= (int)$l['id'] ?>" data-cmp-go>
                        <span><?= e($l['name']) ?></span><em><?= (int)$l['silent_days'] ?> days silent</em>
                    </a>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>
            <div class="modal-footer">
                <?php if ($volBehind): ?>
                <a href="<?= $b ?>/modules/crm/add_lead.php" class="btn btn-primary" data-cmp-go><i class="fa fa-user-plus me-1"></i>Add a lead now</a>
                <?php elseif ($s['overdue'] > 0): ?>
                <a href="<?= $b ?>/modules/crm/my_tasks.php?tab=overdue" class="btn btn-primary" data-cmp-go><i class="fa fa-phone me-1"></i>Open my overdue follow-ups</a>
                <?php endif; ?>
                <button type="button" class="btn btn-outline-secondary" data-cmp-ack>I understand</button>
            </div>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', function () {
    var el = document.getElementById('cmpModal');
    if (!el || !window.bootstrap) return;
    // Out of the page body, so nothing on the page can hold it.
    document.body.appendChild(el);
    var m = window.bootstrap.Modal.getOrCreateInstance(el);
    var url = <?= json_encode($b . '/modules/crm/api/compliance_ack.php') ?>;
    function ack() {
        return fetch(url, { method: 'POST', credentials: 'same-origin' }).catch(function () {});
    }
    el.querySelector('[data-cmp-ack]').addEventListener('click', function () {
        this.disabled = true;
        ack().then(function () { m.hide(); });
    });
    el.querySelectorAll('[data-cmp-go]').forEach(function (a) {
        a.addEventListener('click', function (e) {
            e.preventDefault();
            var href = a.getAttribute('href');
            ack().then(function () { location.href = href; });
        });
    });
    m.show();
});
</script>
    <?php endif;
}

} // function_exists('crmcBanner')
