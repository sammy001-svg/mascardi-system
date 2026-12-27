<?php
/**
 * A Customer Relations agent acknowledges their outstanding compliance
 * warnings: the button on the pop-up they get the first time they open the
 * system on a day they are behind. When they acknowledged is recorded, so the
 * report can show that every warning was seen.
 *
 * POST, with the page's token. Answers {ok}.
 */
require_once __DIR__ . '/../../../includes/functions.php';
require_once __DIR__ . '/../_compliance.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isLoggedIn()) {
    http_response_code(405);
    echo json_encode(['ok' => false]);
    exit;
}
$token = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
if ($token === '' || !hash_equals(csrfToken(), $token)) {
    http_response_code(419);
    echo json_encode(['ok' => false, 'error' => 'The page has expired. Reload it.']);
    exit;
}

try {
    $db = getDB();
    crmcEnsureSchema($db);
    $uid = (int)authUser()['id'];
    $st = $db->prepare("UPDATE crm_compliance_warnings SET acknowledged_at = NOW() WHERE user_id = ? AND acknowledged_at IS NULL");
    $st->execute([$uid]);
    if ($st->rowCount() > 0) {
        logActivity('update', 'crm_compliance_warnings', $uid, 'Acknowledged ' . $st->rowCount() . ' compliance warning(s)');
    }
    unset($_SESSION['crmc_banner']);
    echo json_encode(['ok' => true]);
} catch (\Throwable $e) {
    error_log('compliance_ack: ' . $e->getMessage());
    echo json_encode(['ok' => false]);
}
