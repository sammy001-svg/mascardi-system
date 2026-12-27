<?php
/**
 * The "Automatic messages" card on a lead's page (view_lead.php): what Karl has
 * sent this lead and when, when the next check-in goes, and a switch to stop
 * them (or start them again). Expects $db and $lead. See _automsg.php.
 */
require_once __DIR__ . '/_automsg.php';

$__am  = amLeadStatus($db, $lead);
$__S   = $__am['settings'];
$__dt  = static fn(?string $v, string $f = 'j M Y, H:i'): string => $v ? date($f, strtotime($v)) : '';
$__how = static function (array $m): string {
    $via = array_keys(array_filter(['WhatsApp' => $m['whatsapp'] === 'sent', 'e-mail' => $m['email'] === 'sent']));
    return $via ? ' by ' . implode(' and ', $via) : '';
};
$__now = (string)amClock($db)['now'];

// The welcome: sent, due, or why it will not go.
$__w = $__am['welcome'];
if ($__w) {
    $__welcome = match ($__w['status']) {
        'sent'    => ['ok', 'Sent ' . $__dt($__w['done_at']) . $__how($__w)],
        'failed'  => ['bad', 'Could not be sent' . ((int)$__w['attempts'] < AM_ATTEMPTS ? ', will try again' : '') . ($__w['error'] ? ': ' . $__w['error'] : '')],
        'skipped' => ['mute', 'Not sent: no number or address to send it to'],
        default   => ['info', 'Being sent'],
    };
} else {
    $__created = (string)$lead['created_at'];
    $__since   = $__S['since'] !== '' ? date('Y-m-d H:i:s', strtotime($__S['since'] . ' -1 day')) : '';
    $__welcome = match (true) {
        !$__S['enabled']                                 => ['mute', 'Not sent while automatic messages are off'],
        !$__S['welcome']                                 => ['mute', 'The welcome is switched off'],
        !empty($lead['import_batch'])                    => ['mute', 'Not sent to leads imported from a spreadsheet'],
        $lead['stage'] === 'lost'                        => ['mute', 'Not sent: the lead is Lost'],
        $__since === '' || $__created < $__since         => ['mute', 'Entered before the welcome began'],
        strtotime($__created) < strtotime($__now) - 7 * 86400 => ['mute', 'Not sent: more than a week has passed'],
        default                                          => ['info', 'Goes out from ' . $__dt(date('Y-m-d H:i:s', strtotime($__created . ' +1 day')))],
    };
}
$__tone = ['ok' => 'text-success', 'bad' => 'text-danger', 'info' => 'text-primary', 'mute' => 'text-muted'];
$__badge = !$__S['enabled'] ? ['secondary', 'Off for everyone'] : ($__am['optedOut'] ? ['danger', 'Stopped'] : ['success', 'On']);
$__optHow = $__am['optedBy'] === 'whatsapp' ? 'they replied STOP on WhatsApp'
          : ($__am['optedBy'] === 'email' ? 'they unsubscribed from the e-mails' : 'stopped by ' . $__am['optedBy']);
?>
<div class="card mb-3">
    <div class="card-header fw-semibold d-flex justify-content-between align-items-center">
        <span><i class="fa fa-robot me-2 text-primary"></i>Automatic messages</span>
        <span class="badge bg-<?= $__badge[0] ?>"><?= e($__badge[1]) ?></span>
    </div>
    <div class="card-body" style="font-size:13px">
        <?php if (!$__S['enabled']): ?>
        <p class="text-muted mb-2">Karl's automatic messages are switched off for every lead.<?php if (hasRole(['general_manager', 'sales_manager'])): ?> <a href="<?= BASE_URL ?>/modules/crm/auto_messages.php">Automatic messages</a><?php endif; ?></p>
        <?php endif; ?>

        <?php if ($__am['optedOut']): ?>
        <p class="text-danger mb-2"><i class="fa fa-hand me-1"></i>Stopped <?= e($__dt($__am['optedAt'], 'j M Y')) ?>: <?= e($__optHow) ?>. Karl will not message this lead.</p>
        <?php else: ?>
        <dl class="row mb-2">
            <dt class="col-5 text-muted fw-normal">Welcome</dt>
            <dd class="col-7 <?= $__tone[$__welcome[0]] ?>"><?= e($__welcome[1]) ?></dd>
            <dt class="col-5 text-muted fw-normal">Check-in</dt>
            <dd class="col-7">
                <?php if (!$__S['checkin']): ?><span class="text-muted">Switched off</span>
                <?php elseif (!$__am['inCadence']): ?><span class="text-muted">Only while the lead is Hot, Lukewarm or Cold</span>
                <?php else: ?>
                    Every <?= (int)$__S['days'] ?> days. Next <?= $__am['next'] <= $__now ? '<b>due now</b>' : 'on <b>' . e($__dt($__am['next'], 'j M')) . '</b>' ?>
                    <?php if ($__am['lastCheckin']): ?><div class="small text-muted"><?= (int)$__am['checkins'] ?> sent, the last <?= e($__dt($__am['lastCheckin']['done_at'], 'j M')) ?><?= e($__how($__am['lastCheckin'])) ?></div><?php endif; ?>
                <?php endif; ?>
            </dd>
        </dl>
        <?php if (!$__am['reachable']): ?>
        <p class="text-warning-emphasis small mb-2"><i class="fa fa-triangle-exclamation me-1"></i>No phone number or e-mail on this lead, so nothing can be sent.</p>
        <?php endif; ?>
        <?php endif; ?>

        <?php if (canWrite('crm')): ?>
        <form method="POST" class="mt-1"
              onsubmit="return confirm('<?= $__am['optedOut'] ? 'Start Karl\\\'s automatic messages to this lead again? Only if the customer has asked for it.' : 'Stop Karl\\\'s automatic messages to this lead?' ?>')">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="auto_msg_toggle">
            <input type="hidden" name="to" value="<?= $__am['optedOut'] ? 'start' : 'stop' ?>">
            <button type="submit" class="btn btn-sm <?= $__am['optedOut'] ? 'btn-outline-success' : 'btn-outline-secondary' ?>">
                <i class="fa <?= $__am['optedOut'] ? 'fa-play' : 'fa-hand' ?> me-1"></i><?= $__am['optedOut'] ? 'Start again' : 'Stop automatic messages' ?>
            </button>
        </form>
        <?php endif; ?>
    </div>
</div>
