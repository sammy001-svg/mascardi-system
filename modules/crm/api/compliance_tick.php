<?php
/**
 * Starts the Customer Relations compliance runs that are due (_compliance.php):
 * today's warnings, and on or after Monday last week's report.
 *
 * Called by footer.php in the background, once a day per browser, so the runs
 * happen even where no scheduled task has been set up. Each run is claimed in
 * the database for its day or week, so however many people's browsers ask, it
 * happens once. scripts/cron/crm_compliance.php does the same on a schedule.
 *
 * POST, signed in, with the page's token (footer.php adds it to every fetch).
 */
require_once __DIR__ . '/../../../includes/functions.php';
require_once __DIR__ . '/../_compliance.php';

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

// Nobody waits on this: the session is let go so the person's other requests
// carry on, and the run finishes even if they leave the page.
session_write_close();
ignore_user_abort(true);
@set_time_limit(180);

try {
    $ran = crmcTick(getDB());
    echo json_encode(['ok' => true, 'ran' => $ran]);
} catch (\Throwable $e) {
    error_log('compliance_tick: ' . $e->getMessage());
    echo json_encode(['ok' => false]);
}
