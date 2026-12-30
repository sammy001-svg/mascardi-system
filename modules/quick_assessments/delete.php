<?php
/**
 * Delete a Client Service Assessment (or a Quick Assessment made before CS took
 * over the form), with its photographs: administrators and the Workshop
 * Manager (qaCanDelete, see canDelete() in includes/auth.php).
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_schema.php';
requireLogin();

$db = getDB();
qaEnsureSchema($db);

$id = (int)($_GET['id'] ?? 0);
$qa = $db->prepare("SELECT * FROM quick_assessments WHERE id = ?");
$qa->execute([$id]);
$assessment = $qa->fetch(PDO::FETCH_ASSOC);

if (!$assessment) {
    setFlash('error', 'Assessment not found.');
    redirect(qaListUrl(['desk' => 'cs']));
}
$isCs = qaIsCs($assessment);
if (!qaCanSee($isCs) || !qaCanDelete($isCs)) {
    setFlash('error', 'You do not have permission to delete this assessment.');
    redirect(BASE_URL . '/modules/quick_assessments/view.php?id=' . $id);
}

$photos = qaImages($db, $id);
try {
    $db->beginTransaction();
    $db->prepare("DELETE FROM quick_assessment_images WHERE qa_id = ?")->execute([$id]);
    $db->prepare("DELETE FROM quick_assessments WHERE id = ?")->execute([$id]);
    $db->commit();
} catch (\Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    error_log('quick_assessments/delete: ' . $e->getMessage());
    setFlash('error', "Assessment {$assessment['assessment_number']} could not be deleted: it is still referenced by other records.");
    redirect(BASE_URL . '/modules/quick_assessments/view.php?id=' . $id);
}
qaImageFilesDelete($photos);

$vehicle = trim(($assessment['car_make'] ?? '') . ' ' . ($assessment['car_model'] ?? '') . ' ' . ($assessment['car_registration'] ?? ''));
logActivity('delete', 'quick_assessments', $id, 'Deleted ' . strtolower(qaTitle($assessment)) . ' ' . $assessment['assessment_number']
    . ($vehicle !== '' ? ' (' . $vehicle . ')' : '') . ($photos ? ', with ' . count($photos) . ' photograph(s)' : ''));
setFlash('success', "Assessment {$assessment['assessment_number']} deleted.");

// Back to the list it was opened from: the CS list, for a CS.
redirect(qaListUrl($assessment));
