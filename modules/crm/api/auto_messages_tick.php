<?php
/**
 * Sends the next few of Karl's automatic messages to leads (_automsg.php), if
 * any are due and it is inside the sending hours.
 *
 * Called by footer.php in the background from any open page, every ten minutes
 * at most per browser, so the messages go out through the day even where no
 * scheduled task has been set up. The server runs a pass at most every eight
 * minutes however many browsers ask, and one pass at a time.
 * scripts/cron/crm_auto_messages.php does the same on a schedule.
 *
 * POST, signed in, with the page's token (footer.php adds it to every fetch).
 */
require_once __DIR__ . '/../../../includes/functions.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isLoggedIn()) {
    http_response_code(204);
    exit;
}
$token = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
if ($token === '' || !hash_equals(csrfToken(), $token)) {
    http_response_code(204);
    exit;
}
if ((string)getSetting('crm_auto_enabled', '0') !== '1') {
    echo json_encode(['ok' => true, 'ran' => false]);
    exit;
}

// Nobody waits on this: the session is let go so the person's other requests
// carry on, and the pass finishes even if they leave the page.
session_write_close();
ignore_user_abort(true);
@set_time_limit(240);

require_once __DIR__ . '/../_automsg.php';
try {
    $r = amTick(getDB());
    echo json_encode(['ok' => true, 'ran' => !empty($r['ran']), 'sent' => (int)($r['sent'] ?? 0)]);
} catch (\Throwable $e) {
    error_log('auto_messages_tick: ' . $e->getMessage());
    echo json_encode(['ok' => false]);
}
