<?php
/**
 * Automatic client reminders, for cron: invoices due and overdue, services
 * due, and the monthly statement (see _reminders.php).
 *
 * The sweep also rides on the notification poll, so with somebody signed in
 * this is not needed. It matters on the days nobody is.
 *
 * On the command line:
 *     php modules/clients/cron_reminders.php            send what is due
 *     php modules/clients/cron_reminders.php --dry      say what would go, send nothing
 *     php modules/clients/cron_reminders.php --cap=30   at most 30 messages this run
 *
 * Or over HTTP, with the same secret the WhatsApp webhook uses:
 *     curl "https://…/modules/clients/cron_reminders.php?k=SECRET"
 *
 * Suggested cron, once an hour in the daytime (messages only go out between the
 * hours set in Settings, so running it at night sends nothing):
 *     0 8-18 * * * php /home/USER/public_html/modules/clients/cron_reminders.php
 */

define('RUNNING_CRON', true);
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_reminders.php';

$cli = PHP_SAPI === 'cli';
if (!$cli) {
    $secret = trim((string)getSetting('wa_webhook_secret', ''));
    if ($secret === '' || !hash_equals($secret, (string)($_GET['k'] ?? ''))) {
        http_response_code(404);
        error_log('client reminders cron: rejected a call with a bad or missing key from ' . ($_SERVER['REMOTE_ADDR'] ?? '?'));
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
}

$args = $argv ?? [];
$dry  = in_array('--dry', $args, true) || (!$cli && !empty($_GET['dry']));
$cap  = 50;
foreach ($args as $a) if (str_starts_with($a, '--cap=')) $cap = max(1, min(500, (int)substr($a, 6)));

$db = getDB();
try {
    $r = crSweep($db, $cap, $dry);
} catch (\Throwable $e) {
    error_log('client reminders cron: ' . $e->getMessage());
    $r = ['planned' => 0, 'sent' => 0, 'failed' => 0, 'skipped' => 0, 'items' => [], 'error' => $e->getMessage()];
}
if (!$dry) {
    try {
        $db->prepare("INSERT INTO settings (setting_key, setting_value) VALUES ('client_auto_last_sweep', UNIX_TIMESTAMP())
                      ON DUPLICATE KEY UPDATE setting_value = UNIX_TIMESTAMP()")->execute();
    } catch (\Throwable $e) {}
}

$summary = ['dry' => $dry, 'quiet_hours' => $r['quiet'] ?? false, 'planned' => $r['planned'], 'sent' => $r['sent'], 'failed' => $r['failed'], 'skipped' => $r['skipped'],
            'items' => array_map(static fn($i) => ['kind' => $i['kind'], 'client' => $i['client']['name'], 'what' => $i['what'], 'ok' => $i['ok'] ?? null, 'detail' => $i['detail'] ?? ''], $r['items'])];
if (isset($r['error'])) $summary['error'] = $r['error'];

if ($cli) {
    echo ($dry ? '[dry run] ' : ''), ($summary['quiet_hours'] ? 'Outside sending hours: nothing sent.' : "Planned {$summary['planned']}, sent {$summary['sent']}, failed {$summary['failed']}, skipped {$summary['skipped']}."), "\n";
    foreach ($summary['items'] as $i) echo '  ', $i['kind'], ' · ', $i['client'], ' · ', $i['what'], $i['ok'] === null ? '' : ($i['ok'] ? ' · sent' : ' · FAILED: ' . $i['detail']), "\n";
} else {
    echo json_encode($summary);
}
