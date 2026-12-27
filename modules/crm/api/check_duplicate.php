<?php
/**
 * As-you-type duplicate check for the New Lead form.
 *
 * Answers { duplicates: [ {id, name, phone, email, stage, matched} ] }, where
 * matched says which field found it: phone and email use the same rule the
 * server refuses a save on (_dupes.php), so the form can never say "fine" to
 * something the save will turn down. A name is only ever a hint: it is looked
 * up exactly, and nothing is refused on it.
 */
require_once __DIR__ . '/../../../includes/functions.php';
require_once __DIR__ . '/../_dupes.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

if (!isLoggedIn() || !canAccess('crm')) {
    echo json_encode(['duplicates' => []]);
    exit;
}

$db    = getDB();
$phone = trim((string)($_GET['phone'] ?? ''));
$email = trim((string)($_GET['email'] ?? ''));
$name  = trim((string)($_GET['name']  ?? ''));
$out   = [];

$pick = static fn(array $r, string $by): array => [
    'id' => (int)$r['id'], 'name' => (string)$r['name'], 'phone' => (string)($r['phone'] ?? ''),
    'email' => (string)($r['email'] ?? ''), 'stage' => ucwords(str_replace('_', ' ', (string)$r['stage'])), 'matched' => $by,
];

if ($phone !== '' && ($d = crmFindDuplicateLead($db, $phone, null))) $out[] = $pick($d, 'phone');
if ($email !== '' && ($d = crmFindDuplicateLead($db, null, $email))) $out[] = $pick($d, 'email');
if ($name !== '' && mb_strlen($name) >= 3) {
    try {
        $st = $db->prepare("SELECT id, name, phone, email, stage FROM crm_leads WHERE LOWER(TRIM(name)) = LOWER(?) ORDER BY id LIMIT 3");
        $st->execute([$name]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[] = $pick($r, 'name');
    } catch (\Throwable $e) {}
}

echo json_encode(['duplicates' => $out]);
