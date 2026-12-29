<?php
/**
 * Client portal: hands a customer one of their own files.
 *
 *   ?t=lead&id=N  paperwork on their purchase (crm_lead_documents): theirs if it
 *                 is filed against them, or against one of their own purchases;
 *   ?t=car&id=N   a document kept for one of their cars (car_documents).
 *
 * Anything else, or a file that is not theirs, answers 404, the same as a file
 * that does not exist, so nothing is given away by guessing numbers. Only the
 * formats a browser renders safely are shown inline; everything else downloads.
 */
require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/includes/portal.php';
requireClientLogin();
$cid = (int)clientAuth()['id'];
$db  = getDB();

$t  = (string)($_GET['t'] ?? '');
$id = (int)($_GET['id'] ?? 0);
$notFound = static function (): void { http_response_code(404); exit('Document not found.'); };
if ($id <= 0) $notFound();

$doc = null; $path = '';
if ($t === 'lead') {
    require_once __DIR__ . '/../modules/crm/_documents.php';
    $doc = cpRow($db, "SELECT d.* FROM crm_lead_documents d
                        WHERE d.id = ? AND (d.client_id = ? OR d.lead_id IN (SELECT id FROM crm_leads WHERE client_id = ?))",
                 [$id, $cid, $cid]);
    if ($doc) $path = leadDocsDir() . basename((string)$doc['file_path']);
} elseif ($t === 'car') {
    $ids = cpCarIds($db, $cid);
    if ($ids) {
        $doc = cpRow($db, "SELECT * FROM car_documents WHERE id = ? AND car_id IN (" . cpIn($ids) . ")", array_merge([$id], $ids));
        if ($doc) $path = BASE_PATH . '/uploads/car_docs/' . basename((string)$doc['file_path']);
    }
}
if (!$doc || $path === '' || !is_file($path)) $notFound();

$mime   = (string)($doc['mime_type'] ?: (@mime_content_type($path) ?: 'application/octet-stream'));
$name   = (string)($doc['file_name'] ?: 'document');
$inline = isset($_GET['view']) && in_array($mime, ['application/pdf', 'image/jpeg', 'image/png', 'image/gif', 'image/webp'], true);

header('Content-Type: ' . $mime);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . '; filename="' . str_replace(['"', "\r", "\n"], '', $name) . '"');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=600');
readfile($path);
exit;
