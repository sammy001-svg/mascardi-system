<?php
/**
 * Customer Relations compliance, on a schedule.
 *
 * Issues today's warnings to every Customer Relations agent who is behind on
 * the weekly lead target or has inactive leads, and on Mondays sends last
 * week's report to the general manager, the administrators and the people named
 * in the report's settings. See modules/crm/_compliance.php for the rules.
 *
 * The system also starts these runs itself when the first person opens it each
 * day, so a schedule is a backstop, not a requirement. Each run happens once
 * per day (or week) however it is started.
 *
 * Windows Task Scheduler:
 *   Program:   C:\xampp\php\php.exe
 *   Arguments: "C:\Mascardi Systems\mascardi-system\scripts\cron\crm_compliance.php"
 *   Schedule:  Daily, 07:30
 *
 * Linux cron:
 *   30 7 * * * /usr/bin/php /var/www/mascardi/scripts/cron/crm_compliance.php
 */

define('CRON_RUN', true);
if (PHP_SAPI === 'cli') {
    $_SERVER['HTTP_HOST']      = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $_SERVER['SCRIPT_NAME']    = '/scripts/cron/crm_compliance.php';
    $_SERVER['REQUEST_METHOD'] = 'GET';
}

require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/../../modules/crm/_compliance.php';

$start = microtime(true);
$db    = getDB();
$ran   = [];
$error = '';
try {
    $ran = crmcTick($db);
} catch (\Throwable $e) {
    $error = $e->getMessage();
}

$ms  = (int)((microtime(true) - $start) * 1000);
$msg = $error !== '' ? 'Failed: ' . $error
     : ($ran ? json_encode($ran) : 'Nothing due: today\'s and this week\'s runs have already happened.');
try {
    $db->prepare("INSERT INTO cron_runs (job_name, status, duration_ms, records, message) VALUES (?,?,?,?,?)")
       ->execute(['crm_compliance', $error !== '' ? 'error' : ($ran ? 'success' : 'skipped'), $ms, count($ran), $msg]);
} catch (\Throwable $_) {}

if (PHP_SAPI === 'cli') {
    echo '[' . date('Y-m-d H:i:s') . '] crm_compliance: ' . $msg . " ({$ms}ms)\n";
}
