<?php
/**
 * Star or unstar a lead: the star on a card on the All Leads page.
 *
 * A star is personal. It marks the leads a person wants to keep in sight, and
 * touches nothing about the lead itself, so starring needs read access to the
 * CRM rather than write access. Each person's stars are their own
 * (crm_lead_stars, one row per person and lead), and the leads page filters on
 * them with Starred.
 *
 * POST lead_id, csrf_token (or the X-CSRF-Token header, which footer.php adds
 * to every fetch). Answers JSON: {ok, starred} or {ok:false, error}.
 */
require_once __DIR__ . '/../../../includes/functions.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function starLeadFail(int $code, string $error): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $error]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') starLeadFail(405, 'Use POST.');
if (!isLoggedIn())                          starLeadFail(401, 'Your session has ended. Sign in again.');
if (!canAccess('crm'))                      starLeadFail(403, 'You cannot open leads.');

// The same token check verifyCsrf() makes, answered in JSON.
$token = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
if ($token === '' || !hash_equals(csrfToken(), $token)) {
    starLeadFail(419, 'The page has expired. Reload it and try again.');
}

$id = (int)($_POST['lead_id'] ?? 0);
if ($id <= 0) starLeadFail(422, 'No lead given.');

try {
    $db = getDB();
    $db->exec("CREATE TABLE IF NOT EXISTS crm_lead_stars (
        user_id    INT       NOT NULL,
        lead_id    INT       NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, lead_id),
        INDEX idx_lead (lead_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $st = $db->prepare("SELECT id, assigned_to FROM crm_leads WHERE id = ?");
    $st->execute([$id]);
    $lead = $st->fetch(PDO::FETCH_ASSOC);
    if (!$lead) starLeadFail(404, 'That lead no longer exists.');

    $me  = authUser();
    $uid = (int)$me['id'];
    // An agent works their own leads only, as everywhere else in the CRM.
    if (($me['role'] ?? '') === 'customer_relations' && (int)$lead['assigned_to'] !== $uid) {
        starLeadFail(403, 'You can only star leads assigned to you.');
    }

    $has = $db->prepare("SELECT 1 FROM crm_lead_stars WHERE user_id = ? AND lead_id = ?");
    $has->execute([$uid, $id]);
    if ($has->fetchColumn()) {
        $db->prepare("DELETE FROM crm_lead_stars WHERE user_id = ? AND lead_id = ?")->execute([$uid, $id]);
        $starred = false;
    } else {
        $db->prepare("INSERT IGNORE INTO crm_lead_stars (user_id, lead_id) VALUES (?, ?)")->execute([$uid, $id]);
        $starred = true;
    }

    echo json_encode(['ok' => true, 'starred' => $starred]);
} catch (\Throwable $e) {
    error_log('star_lead: ' . $e->getMessage());
    starLeadFail(500, 'The star could not be saved. Try again.');
}
