<?php
/**
 * A check-in from a page that is open and being used (includes/presence.php).
 * Counts towards the person's time on the system today. Only for those whose
 * time is kept (Customer Relations); anybody else is answered and ignored.
 *
 * POST path, page (1 on a page load), with the page's token. Answers 204.
 */
require_once __DIR__ . '/../../../includes/functions.php';
require_once __DIR__ . '/../../../includes/presence.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isLoggedIn()) { http_response_code(204); exit; }
$token = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
if ($token === '' || !hash_equals(csrfToken(), $token)) { http_response_code(204); exit; }

$me = authUser();
// Let the session go: this must never hold up the person's other requests.
session_write_close();
if ($me && presenceTracked($me)) {
    presenceBeat(getDB(), (int)$me['id'], (string)($_POST['path'] ?? ''), !empty($_POST['page']));
}
http_response_code(204);
