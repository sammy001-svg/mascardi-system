<?php
/**
 * Delete a part. Administrators only, as before; now by a posted form (with
 * its security token) rather than a plain link, so a link opened by mistake,
 * or prefetched by a browser, can never remove a part.
 */
require_once __DIR__ . '/../../includes/functions.php';
requireLogin();
requireRole('admin');
$db   = getDB();
$back = BASE_URL . '/modules/inventory/index.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    setFlash('error', 'Delete a part with the bin button on Parts Inventory.');
    redirect($back);
}

$id = (int)($_POST['id'] ?? 0);
if (!$id) redirect($back);

$st = $db->prepare("SELECT part_name, part_number, quantity, unit FROM inventory WHERE id=?");
$st->execute([$id]);
$part = $st->fetch();
if (!$part) { setFlash('error', 'That part is no longer on file.'); redirect($back); }

try {
    $db->prepare("DELETE FROM inventory WHERE id=?")->execute([$id]);
    logActivity('delete', 'inventory', $id,
        'Deleted part ' . $part['part_name'] . ($part['part_number'] ? ' (' . $part['part_number'] . ')' : ''), $part, null);
    setFlash('success', 'Deleted ' . $part['part_name'] . ' from Parts Inventory.');
} catch (PDOException $e) {
    setFlash('error', 'Cannot delete ' . $part['part_name'] . ': it is referenced in other records, such as its stock movements or an LPO.');
}

redirect($back);
