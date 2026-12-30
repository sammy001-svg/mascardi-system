<?php
/**
 * Delete an assessment (VIP, PDI, MQC, Insurance, or a CS made on the shared
 * checklist before CS moved to its own form): administrators and the Workshop
 * Manager (canDelete('assessments')).
 *
 * Its checklist rows and its photographs go with it: the rows explicitly,
 * since some installs carry the foreign key without ON DELETE CASCADE and
 * would refuse the delete otherwise; the photographs, files and all, because
 * evidence left on disk for a record that no longer exists is just clutter.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_schema.php';
$back = BASE_URL . '/modules/assessments/index.php';
requireDelete('assessments', $back);

$db = getDB();
$id = (int)($_GET['id'] ?? 0);
if (!$id) redirect($back);

$st = $db->prepare("SELECT ca.id, ca.assessment_type, c.make, c.model, c.chassis_number
                      FROM car_assessments ca LEFT JOIN cars c ON c.id = ca.car_id WHERE ca.id = ?");
$st->execute([$id]);
$a = $st->fetch(PDO::FETCH_ASSOC);
if (!$a) {
    setFlash('error', 'Assessment not found.');
    redirect($back);
}
$back .= '?type=' . urlencode((string)$a['assessment_type']);

$photos = assessmentImages($db, $id);
try {
    $db->beginTransaction();
    try { $db->prepare("DELETE FROM assessment_images WHERE assessment_id = ?")->execute([$id]); } catch (\Throwable $_) {}
    try { $db->prepare("DELETE FROM assessment_items WHERE assessment_id = ?")->execute([$id]); } catch (\Throwable $_) {}
    $db->prepare("DELETE FROM car_assessments WHERE id = ?")->execute([$id]);
    $db->commit();
} catch (\Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log('assessments/delete: ' . $e->getMessage());
    setFlash('error', 'This assessment could not be deleted: it is still referenced by other records.');
    redirect(BASE_URL . '/modules/assessments/view.php?id=' . $id);
}

// The files, once the rows are gone: the master and every derivative size.
$dir = BASE_PATH . '/uploads/assessments/';
foreach ($photos as $p) {
    $f = basename((string)$p['file_path']);
    if ($f === '') continue;
    @unlink($dir . $f);
    @unlink($dir . 'thumbs/' . $f);
    foreach (['w480', 'w960', 'w1440'] as $w) {
        @unlink($dir . $w . '/' . $f);
        @unlink($dir . $w . '/' . pathinfo($f, PATHINFO_FILENAME) . '.webp');
    }
}

$vehicle = trim(($a['make'] ?? '') . ' ' . ($a['model'] ?? ''));
logActivity('delete', 'assessments', $id, 'Deleted ' . str_replace('_', ' ', (string)$a['assessment_type']) . ' assessment #' . $id
    . ($vehicle !== '' ? ' (' . $vehicle . ($a['chassis_number'] ? ', ' . $a['chassis_number'] : '') . ')' : '')
    . ($photos ? ', with ' . count($photos) . ' photograph(s)' : ''));
setFlash('success', 'Assessment deleted.');
redirect($back);
