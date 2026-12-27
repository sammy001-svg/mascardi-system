<?php
/**
 * Karl's automatic messages to leads, on a schedule (modules/crm/_automsg.php):
 * the welcome a day after a lead is entered, and the check-in every 14 days
 * while a lead is Hot, Lukewarm or Cold, on WhatsApp and by e-mail.
 *
 * Each pass sends a few, inside the sending hours and under the daily limit set
 * on the Automatic Messages page, so run it every 15 minutes through the day.
 * The system also runs passes itself from the browsers of the people using it,
 * so a schedule is a backstop, not a requirement. Nothing is ever sent twice
 * however the passes are started.
 *
 * Windows Task Scheduler:
 *   Program:   C:\xampp\php\php.exe
 *   Arguments: "C:\Mascardi Systems\mascardi-system\scripts\cron\crm_auto_messages.php"
 *   Schedule:  Daily, 08:00, repeat every 15 minutes for 12 hours
 *
 * Linux cron (every quarter of an hour, 08:00 to 19:45):
 *   0,15,30,45 8-19 * * * /usr/bin/php /var/www/mascardi/scripts/cron/crm_auto_messages.php
 *
 * Flags:
 *   --dry      say who would get what, and send nothing (works while switched off)
 *   --max=N    attempt up to N messages this pass (default 6)
 */

define('CRON_RUN', true);
if (PHP_SAPI === 'cli') {
    $_SERVER['HTTP_HOST']      = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $_SERVER['SCRIPT_NAME']    = '/scripts/cron/crm_auto_messages.php';
    $_SERVER['REQUEST_METHOD'] = 'GET';
}

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../modules/crm/_automsg.php';

$args = $argv ?? [];
$dry  = in_array('--dry', $args, true);
$max  = null;
foreach ($args as $a) {
    if (str_starts_with($a, '--max=')) $max = max(1, min(100, (int)substr($a, 6)));
}

$start = microtime(true);
$db    = getDB();
$r     = [];
$error = '';
try {
    $r = amRun($db, $dry, $max, $dry);
} catch (\Throwable $e) {
    $error = $e->getMessage();
}

$ms  = (int)((microtime(true) - $start) * 1000);
$msg = $error !== '' ? 'Failed: ' . $error
     : (empty($r['ran']) ? (string)($r['reason'] ?? 'Nothing done.')
        : sprintf('%d %s, %d failed, %d with no way to reach them, %d held (mid-conversation), %d asked to stop.%s',
                  $r['sent'], $dry ? 'would be sent' : 'sent', $r['failed'], $r['skipped'], $r['held'], $r['optedOut'],
                  !empty($r['reason']) ? ' ' . $r['reason'] : ''));
if (!$dry) {
    try {
        $db->prepare("INSERT INTO cron_runs (job_name, status, duration_ms, records, message) VALUES (?,?,?,?,?)")
           ->execute(['crm_auto_messages', $error !== '' ? 'error' : (!empty($r['ran']) ? 'success' : 'skipped'), $ms, (int)($r['sent'] ?? 0), $msg]);
    } catch (\Throwable $_) {}
}

if (PHP_SAPI === 'cli') {
    echo '[' . date('Y-m-d H:i:s') . '] crm_auto_messages' . ($dry ? ' (dry run)' : '') . ': ' . $msg . " ({$ms}ms)\n";
    foreach ($r['rows'] ?? [] as $row) {
        printf("  %-28s %-8s whatsapp: %-10s e-mail: %-10s %s\n", mb_substr((string)$row['name'], 0, 28), $row['kind'],
               $row['whatsapp'], $row['email'], $row['result'] . ($row['error'] !== '' ? ' — ' . $row['error'] : ''));
    }
}
