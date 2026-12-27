<?php
/**
 * Re-rate a lead from the pipeline board: drag a card between columns.
 *
 * Only the temperature stages move here: a lead goes from New, Hot, Lukewarm
 * or Cold to Hot, Lukewarm or Cold. Those are a salesperson's judgement and
 * nothing else hangs off them. Reserving (a deposit and its approval), an
 * import order, delivering (the car, the client book, the sales ledger) and
 * losing (a reason) each have their own steps on the lead's page, and the board
 * sends people there for them rather than skipping those steps.
 *
 * POST lead_id, stage, csrf_token (or the X-CSRF-Token header, which footer.php
 * adds to every fetch). Answers JSON: {ok, stage, label} or {ok:false, error},
 * with an HTTP status that says which kind of refusal it was.
 */
require_once __DIR__ . '/../../../includes/functions.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function moveStageFail(int $code, string $error): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $error]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') moveStageFail(405, 'Use POST.');
if (!isLoggedIn())                          moveStageFail(401, 'Your session has ended. Sign in again.');
if (!canAccess('crm') || !canWrite('crm'))  moveStageFail(403, 'You cannot change leads.');

// The same token check verifyCsrf() makes, answered in JSON rather than as a
// page, because the caller is a script.
$token = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
if ($token === '' || !hash_equals(csrfToken(), $token)) {
    moveStageFail(419, 'The page has expired. Reload it and try again.');
}

$labels = ['new' => 'New', 'hot' => 'Hot', 'lukewarm' => 'Lukewarm', 'cold' => 'Cold'];
$from   = ['new', 'hot', 'lukewarm', 'cold'];   // what may be moved
$to     = ['hot', 'lukewarm', 'cold'];          // where it may go

$id    = (int)($_POST['lead_id'] ?? 0);
$stage = (string)($_POST['stage'] ?? '');
if ($id <= 0)                            moveStageFail(422, 'No lead given.');
if (!in_array($stage, $to, true))        moveStageFail(422, 'A lead can only be dragged to Hot, Lukewarm or Cold. Use the lead\'s page for anything else.');

try {
    $db = getDB();
    $st = $db->prepare("SELECT id, name, stage, assigned_to FROM crm_leads WHERE id = ?");
    $st->execute([$id]);
    $lead = $st->fetch(PDO::FETCH_ASSOC);
    if (!$lead) moveStageFail(404, 'That lead no longer exists.');

    $me = authUser();
    // An agent works their own leads only, as everywhere else in the CRM.
    if (($me['role'] ?? '') === 'customer_relations' && (int)$lead['assigned_to'] !== (int)$me['id']) {
        moveStageFail(403, 'You can only move leads assigned to you.');
    }
    $was = (string)$lead['stage'];
    if (!in_array($was, $from, true)) {
        moveStageFail(409, 'This lead is ' . ucwords(str_replace('_', ' ', $was)) . ' now; change it from the lead\'s page.');
    }
    if ($was === $stage) {
        echo json_encode(['ok' => true, 'stage' => $stage, 'label' => $labels[$stage], 'unchanged' => true]);
        exit;
    }

    $db->prepare("UPDATE crm_leads SET stage = ?, updated_at = NOW() WHERE id = ?")->execute([$stage, $id]);
    logActivity('update', 'crm_leads', $id, "Stage changed to: {$stage} (pipeline board)");

    // On the lead's own timeline too, so whoever opens it next can see who
    // re-rated it and when. A failure here must not undo the move.
    try {
        $db->prepare("INSERT INTO crm_activities (lead_id, type, summary, created_by) VALUES (?, 'note', ?, ?)")
           ->execute([$id, 'Moved from ' . ($labels[$was] ?? ucfirst($was)) . ' to ' . $labels[$stage] . ' on the pipeline board', (int)$me['id']]);
    } catch (\Throwable $e) {
        error_log('move_stage activity: ' . $e->getMessage());
    }

    echo json_encode(['ok' => true, 'stage' => $stage, 'label' => $labels[$stage]]);
} catch (\Throwable $e) {
    error_log('move_stage: ' . $e->getMessage());
    moveStageFail(500, 'The lead could not be moved. Try again.');
}
