<?php
/**
 * Delete an inspection checklist and its items: administrators and the
 * Workshop Manager (canDelete('inspections'), see includes/auth.php).
 *
 * The items are deleted explicitly rather than left to the foreign key, since
 * not every install was built with ON DELETE CASCADE on it.
 */
require_once __DIR__ . '/../../includes/functions.php';
$back = BASE_URL . '/modules/inspections/index.php';
requireDelete('inspections', $back);

$db = getDB();
$id = (int)($_GET['id'] ?? 0);
if (!$id) redirect($back);

$st = $db->prepare("SELECT cl.id, cl.checklist_type, cl.status, c.make, c.model, c.chassis_number
                      FROM inspection_checklists cl LEFT JOIN cars c ON c.id = cl.car_id WHERE cl.id = ?");
$st->execute([$id]);
$cl = $st->fetch(PDO::FETCH_ASSOC);
if (!$cl) {
    setFlash('error', 'Inspection checklist not found.');
    redirect($back);
}

try {
    $db->beginTransaction();
    $db->prepare("DELETE FROM inspection_items WHERE checklist_id = ?")->execute([$id]);
    $db->prepare("DELETE FROM inspection_checklists WHERE id = ?")->execute([$id]);
    $db->commit();
} catch (\Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log('inspections/delete: ' . $e->getMessage());
    setFlash('error', 'This checklist could not be deleted: it is still referenced by other records.');
    redirect(BASE_URL . '/modules/inspections/view.php?id=' . $id);
}

$vehicle = trim(($cl['make'] ?? '') . ' ' . ($cl['model'] ?? ''));
logActivity('delete', 'inspections', $id, 'Deleted ' . str_replace('_', '-', (string)$cl['checklist_type']) . ' inspection checklist #' . $id
    . ' (' . $cl['status'] . ')' . ($vehicle !== '' ? ' for ' . $vehicle . ($cl['chassis_number'] ? ', ' . $cl['chassis_number'] : '') : ''));
setFlash('success', 'Inspection checklist deleted.');
redirect($back);
