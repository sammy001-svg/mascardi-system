<?php
/**
 * Quick assessments, and the Client Service Assessment (CS) that is one.
 *
 * The CS desk (modules/assessments/cs.php) uses the Quick Assessment's own form
 * and its own printed report with the full Terms of Business for the customer
 * to sign, not the parts checklist the other four checks (VIP, PDI, MQC,
 * Insurance) share. A CS is therefore a row in quick_assessments marked
 * desk = 'cs', numbered CS-0001 rather than QA-0001.
 *
 * CS records made on the shared checklist before this (car_assessments with
 * assessment_type 'client_service') stay where they are, and every count and
 * list of CS checks takes both.
 */

if (!function_exists('qaEnsureSchema')) {

/** The columns this page set relies on, added where an install lacks them. */
function qaEnsureSchema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    foreach ([
        "ALTER TABLE quick_assessments ADD COLUMN desk VARCHAR(10) NULL DEFAULT NULL",
        "ALTER TABLE quick_assessments ADD INDEX idx_qa_desk (desk, assessment_date)",
        "ALTER TABLE quick_assessments ADD COLUMN client_email VARCHAR(150) NULL",
    ] as $sql) {
        try { $db->exec($sql); } catch (\Throwable $_) { /* already there */ }
    }
}

/** Whether a quick assessment row is a Client Service Assessment. */
function qaIsCs(?array $row): bool
{
    return ($row['desk'] ?? '') === 'cs';
}

/** What the document is called. */
function qaTitle(?array $row): string
{
    return qaIsCs($row) ? 'Client Service Assessment' : 'Quick Assessment';
}

/**
 * Who may see one. A CS is one of the workshop's five checks, so whoever may
 * see the assessments may see it, as before; the mechanics are among them.
 */
function qaCanSee(bool $cs): bool
{
    return canAccess('quick_assessments') || ($cs && canAccess('assessments'));
}

/** Who may record or correct one. */
function qaCanWrite(bool $cs): bool
{
    return canWrite('quick_assessments') || ($cs && canWrite('assessments'));
}

/** Who may delete one: see canDelete() in includes/auth.php. */
function qaCanDelete(bool $cs): bool
{
    return canDelete('quick_assessments') || ($cs && canDelete('assessments'));
}

/** Where to open one for editing. */
function qaEditUrl(array $row): string
{
    return BASE_URL . (qaIsCs($row) ? '/modules/assessments/cs.php?id=' : '/modules/quick_assessments/add.php?id=') . (int)$row['id'];
}

/** Where the list it belongs to is. */
function qaListUrl(?array $row): string
{
    return BASE_URL . (qaIsCs($row) ? '/modules/assessments/index.php?type=client_service' : '/modules/quick_assessments/index.php');
}

/**
 * The vehicle on file for an assessment: the booking's, then one car with this
 * registration, else none. Returns [car_id, client_id] (either may be null).
 * Linked so the vehicle's history and the customer's portal show the CS.
 */
function qaResolveCar(PDO $db, ?int $bookingId, string $reg, ?int $carId = null): array
{
    $client = null;
    if ($bookingId) {
        try {
            $st = $db->prepare("SELECT car_id, client_id FROM service_bookings WHERE id = ?");
            $st->execute([$bookingId]);
            if ($b = $st->fetch(PDO::FETCH_ASSOC)) {
                $carId  = $carId ?: ((int)$b['car_id'] ?: null);
                $client = (int)$b['client_id'] ?: null;
            }
        } catch (\Throwable $_) {}
    }
    $plate = strtoupper(preg_replace('/\s+/', '', $reg) ?? '');
    if (!$carId && $plate !== '') {
        try {
            $st = $db->prepare("SELECT id FROM cars WHERE REPLACE(UPPER(TRIM(registration_number)), ' ', '') = ?");
            $st->execute([$plate]);
            $ids = $st->fetchAll(PDO::FETCH_COLUMN);
            if (count($ids) === 1) $carId = (int)$ids[0];
        } catch (\Throwable $_) {}
    }
    if ($carId) {
        try {
            $st = $db->prepare("SELECT id, client_id, service_client_id FROM cars WHERE id = ?");
            $st->execute([$carId]);
            $c = $st->fetch(PDO::FETCH_ASSOC);
            if (!$c) {
                $carId = null;
            } elseif (!$client) {
                $client = (int)($c['client_id'] ?: $c['service_client_id']) ?: null;
            }
        } catch (\Throwable $_) {}
    }
    if ($client) {
        try {
            $st = $db->prepare("SELECT id FROM clients WHERE id = ?");
            $st->execute([$client]);
            if (!$st->fetchColumn()) $client = null;
        } catch (\Throwable $_) { $client = null; }
    }
    return [$carId ?: null, $client ?: null];
}

/** CS checks recorded on this form between two dates (inclusive). */
function qaCsCount(PDO $db, string $from, string $to): int
{
    qaEnsureSchema($db);
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM quick_assessments WHERE desk = 'cs' AND assessment_date BETWEEN ? AND ?");
        $st->execute([$from, $to]);
        return (int)$st->fetchColumn();
    } catch (\Throwable $_) { return 0; }
}

/** The overall condition as the five-step scale the other checks use. */
function qaConditionAsStatus(?string $c): string
{
    return ['good' => 'good', 'fair' => 'fair', 'needs_attention' => 'poor', 'critical' => 'critical'][(string)$c] ?? 'fair';
}

/* ────────────────────────────────────────────────────────────────────────────
   Photographs of the vehicle as found
   ────────────────────────────────────────────────────────────────────────────
   A CS records the state of a customer's car when it is handed over, and the
   photographs are the evidence when the customer later asks whether a scratch
   was already there. Shaped exactly like assessment_images (the other checks'
   photographs) and stored in the same folder, uploads/assessments/, so the one
   image pipeline (handleUpload, includes/images.php) serves both, and the
   shared photograph panel (modules/assessments/_photos.php) is used as it is.
   Kept in a table of its own because assessment_images.assessment_id points
   at car_assessments, and a CS lives in quick_assessments. */

function qaImagesEnsure(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db->exec("
            CREATE TABLE IF NOT EXISTS quick_assessment_images (
                id            INT AUTO_INCREMENT PRIMARY KEY,
                qa_id         INT NOT NULL,
                file_path     VARCHAR(255) NOT NULL,
                caption       VARCHAR(255) NULL,
                source        ENUM('upload','camera') NOT NULL DEFAULT 'upload',
                sort_order    INT NOT NULL DEFAULT 0,
                created_by    INT NULL,
                created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_qai_qa (qa_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (\Throwable $e) {
        error_log('qaImagesEnsure: ' . $e->getMessage());
    }
}

/** The photographs on one assessment, in the order they were taken. */
function qaImages(PDO $db, int $qaId): array
{
    if ($qaId <= 0) return [];
    qaImagesEnsure($db);
    try {
        $st = $db->prepare("SELECT id, file_path, caption, source, sort_order
                              FROM quick_assessment_images WHERE qa_id = ? ORDER BY sort_order ASC, id ASC");
        $st->execute([$qaId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return [];
    }
}

/** How many photographs each of these assessments carries: [qa_id => n]. */
function qaImageCounts(PDO $db, array $qaIds): array
{
    $ids = array_values(array_filter(array_map('intval', $qaIds)));
    if (!$ids) return [];
    qaImagesEnsure($db);
    try {
        $rows = $db->query("SELECT qa_id, COUNT(*) n FROM quick_assessment_images
                             WHERE qa_id IN (" . implode(',', $ids) . ") GROUP BY qa_id")->fetchAll(PDO::FETCH_ASSOC);
        return array_column($rows, 'n', 'qa_id');
    } catch (\Throwable $e) {
        return [];
    }
}

/**
 * Stores the photographs posted with the form (the whole $_FILES['photos']
 * entry). Every file goes through handleUpload(), which checks the bytes really
 * are an image; a photograph taken with the camera arrives the same way as one
 * chosen from the device. A file that will not store does not lose the
 * assessment: the problem is returned for the page to show.
 *
 * @return string[] problems, empty when everything stored
 */
function qaImagesSave(PDO $db, int $qaId, array $files, array $captions = [], array $sources = [], ?int $userId = null): array
{
    $problems = [];
    if ($qaId <= 0 || empty($files['name']) || !is_array($files['name'])) return $problems;
    qaImagesEnsure($db);
    $dir = BASE_PATH . '/uploads/assessments';

    // After whatever is already attached, so photographs added on a later
    // edit sit after the ones taken on the day.
    $next = 0;
    try {
        $st = $db->prepare("SELECT COALESCE(MAX(sort_order), -1) + 1 FROM quick_assessment_images WHERE qa_id = ?");
        $st->execute([$qaId]);
        $next = (int)$st->fetchColumn();
    } catch (\Throwable $_) {}

    $ins = $db->prepare("INSERT INTO quick_assessment_images (qa_id, file_path, caption, source, sort_order, created_by)
                         VALUES (?,?,?,?,?,?)");
    foreach ($files['name'] as $i => $name) {
        if (($files['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        $one = [
            'name'     => $name,
            'type'     => $files['type'][$i]     ?? '',
            'tmp_name' => $files['tmp_name'][$i] ?? '',
            'error'    => $files['error'][$i]    ?? UPLOAD_ERR_NO_FILE,
            'size'     => $files['size'][$i]     ?? 0,
        ];
        try {
            $stored = handleUpload($one, $dir, ['jpg', 'jpeg', 'png', 'webp']);
            try {
                require_once BASE_PATH . '/includes/images.php';
                imgDerive('assessments', $stored, false);
            } catch (\Throwable $e) {
                error_log('qa image derive: ' . $e->getMessage());
            }
            $cap = trim((string)($captions[$i] ?? ''));
            $ins->execute([$qaId, $stored, $cap !== '' ? mb_substr($cap, 0, 255) : null,
                           ($sources[$i] ?? '') === 'camera' ? 'camera' : 'upload', $next++, $userId]);
        } catch (\Throwable $e) {
            $problems[] = ($name !== '' ? $name . ': ' : '') . $e->getMessage();
        }
    }
    return $problems;
}

/** Removes the photographs ticked for removal, scoped to this assessment. Returns how many went. */
function qaImagesRemove(PDO $db, int $qaId, array $ids): int
{
    $ids = array_values(array_filter(array_map('intval', $ids)));
    if ($qaId <= 0 || !$ids) return 0;
    qaImagesEnsure($db);
    $in  = implode(',', array_fill(0, count($ids), '?'));
    // Scoped to this assessment, so a forged id cannot remove another's evidence.
    $sel = $db->prepare("SELECT id, file_path FROM quick_assessment_images WHERE qa_id = ? AND id IN ($in)");
    $sel->execute(array_merge([$qaId], $ids));
    $gone = $sel->fetchAll(PDO::FETCH_ASSOC);
    $del = $db->prepare("DELETE FROM quick_assessment_images WHERE qa_id = ? AND id = ?");
    foreach ($gone as $g) $del->execute([$qaId, (int)$g['id']]);
    qaImageFilesDelete($gone);
    return count($gone);
}

/** Deletes photograph files from disk: the master and every derivative size. */
function qaImageFilesDelete(array $rows): void
{
    $dir = BASE_PATH . '/uploads/assessments/';
    foreach ($rows as $r) {
        $f = basename((string)($r['file_path'] ?? ''));
        if ($f === '') continue;
        @unlink($dir . $f);
        @unlink($dir . 'thumbs/' . $f);
        foreach (['w480', 'w960', 'w1440'] as $w) {
            @unlink($dir . $w . '/' . $f);
            @unlink($dir . $w . '/' . pathinfo($f, PATHINFO_FILENAME) . '.webp');
        }
    }
}

/** The best picture to print: the 960px size where it exists, else the file. */
function qaImagePrintUrl(string $file): string
{
    require_once BASE_PATH . '/includes/images.php';
    return imgFallbackUrl('assessments', $file, 960);
}

} // function_exists('qaEnsureSchema')
