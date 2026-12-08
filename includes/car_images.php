<?php
/**
 * The order a vehicle's photographs are shown in.
 *
 * Until now there was none. Every gallery read "ORDER BY is_primary DESC" and
 * then fell back to whichever of created_at or id the author of that query
 * happened to pick, so the same car showed its pictures in one order on the
 * website, another on the shared page, and a third in the lead panel. Nobody
 * could put the best photograph second, or the interior shots together.
 *
 * One idea makes the rest simple: **position decides, and the first photograph
 * is the primary one.** Drag a picture to the front and it becomes the
 * thumbnail; mark a picture primary and it moves to the front. The two can
 * never disagree, which matters because roughly fifteen queries elsewhere
 * select the thumbnail with "WHERE is_primary = 1 LIMIT 1" and none of them
 * need to know this feature exists.
 */

/** The one ordering, so the galleries cannot drift apart again. */
const CAR_IMAGE_ORDER = 'ORDER BY sort_order ASC, is_primary DESC, id ASC';

/**
 * Adds the column, once, and gives the photographs already on file the order
 * they are being shown in today — so turning this on changes nothing visible
 * until somebody actually drags something.
 */
function carImagesMigrate(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    $added = false;
    try {
        $db->exec("ALTER TABLE car_images ADD COLUMN sort_order INT NOT NULL DEFAULT 0");
        $added = true;
    } catch (\Throwable $e) {
        // Already there. Nothing to do.
    }
    if (!$added) return;

    try {
        $db->exec("CREATE INDEX idx_ci_order ON car_images (car_id, sort_order)");
    } catch (\Throwable $e) { /* already indexed */ }

    /* The order they appear in now, frozen. Done per car rather than with one
       clever window function, because this has to run on MySQL 5.7 as well. */
    try {
        $cars = $db->query("SELECT DISTINCT car_id FROM car_images")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $read = $db->prepare("SELECT id FROM car_images WHERE car_id = ?
                              ORDER BY is_primary DESC, created_at ASC, id ASC");
        $write = $db->prepare("UPDATE car_images SET sort_order = ? WHERE id = ?");
        foreach ($cars as $carId) {
            $read->execute([$carId]);
            foreach ($read->fetchAll(PDO::FETCH_COLUMN) as $i => $imgId) {
                $write->execute([$i, (int)$imgId]);
            }
        }
    } catch (\Throwable $e) {
        error_log('carImagesMigrate backfill: ' . $e->getMessage());
    }
}

/** A vehicle's photographs, in the order they should be shown. */
function carImages(PDO $db, int $carId): array
{
    carImagesMigrate($db);
    try {
        $st = $db->prepare("SELECT * FROM car_images WHERE car_id = ? " . CAR_IMAGE_ORDER);
        $st->execute([$carId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (\Throwable $e) {
        error_log('carImages: ' . $e->getMessage());
        return [];
    }
}

/**
 * Writes a new arrangement.
 *
 * Only the ids that genuinely belong to this car are accepted, and any
 * photograph the caller forgot to mention keeps its place at the end rather
 * than being dropped — a reorder must never be able to lose a picture.
 *
 * @param  int[] $ids image ids, front first
 * @return array{ok:bool, moved:int, error:string}
 */
function carImagesReorder(PDO $db, int $carId, array $ids): array
{
    carImagesMigrate($db);

    try {
        $st = $db->prepare("SELECT id FROM car_images WHERE car_id = ? " . CAR_IMAGE_ORDER);
        $st->execute([$carId]);
        $mine = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    } catch (\Throwable $e) {
        return ['ok' => false, 'moved' => 0, 'error' => 'Those photographs could not be read.'];
    }
    if (!$mine) return ['ok' => false, 'moved' => 0, 'error' => 'This vehicle has no photographs.'];

    // What was asked for, less anything that is not this car's and less
    // repeats; then everything else, in the order it already had.
    $wanted = [];
    foreach ($ids as $raw) {
        $i = (int)$raw;
        if ($i > 0 && in_array($i, $mine, true) && !in_array($i, $wanted, true)) $wanted[] = $i;
    }
    foreach ($mine as $i) if (!in_array($i, $wanted, true)) $wanted[] = $i;

    try {
        $db->beginTransaction();
        $pos = $db->prepare("UPDATE car_images SET sort_order = ? WHERE id = ? AND car_id = ?");
        foreach ($wanted as $i => $imgId) $pos->execute([$i, $imgId, $carId]);

        // The front one is the thumbnail, everywhere, by definition.
        $db->prepare("UPDATE car_images SET is_primary = 0 WHERE car_id = ?")->execute([$carId]);
        $db->prepare("UPDATE car_images SET is_primary = 1 WHERE id = ? AND car_id = ?")
           ->execute([$wanted[0], $carId]);
        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('carImagesReorder: ' . $e->getMessage());
        return ['ok' => false, 'moved' => 0, 'error' => 'The new order could not be saved.'];
    }

    return ['ok' => true, 'moved' => count($wanted), 'error' => ''];
}

/**
 * Closes the gaps and makes sure exactly one photograph is the primary.
 *
 * Called after an upload or a delete, so positions stay 0..n-1 and a car whose
 * first picture was deleted gets a new thumbnail rather than none.
 */
function carImagesNormalise(PDO $db, int $carId): void
{
    carImagesMigrate($db);
    try {
        $st = $db->prepare("SELECT id FROM car_images WHERE car_id = ? " . CAR_IMAGE_ORDER);
        $st->execute([$carId]);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
        if (!$ids) return;

        $pos = $db->prepare("UPDATE car_images SET sort_order = ? WHERE id = ?");
        foreach ($ids as $i => $imgId) $pos->execute([$i, $imgId]);

        $db->prepare("UPDATE car_images SET is_primary = 0 WHERE car_id = ?")->execute([$carId]);
        $db->prepare("UPDATE car_images SET is_primary = 1 WHERE id = ?")->execute([$ids[0]]);
    } catch (\Throwable $e) {
        error_log('carImagesNormalise: ' . $e->getMessage());
    }
}

/** Moves one photograph to the front, which is what "make this primary" means. */
function carImagesMakeFirst(PDO $db, int $carId, int $imageId): bool
{
    carImagesMigrate($db);
    try {
        $st = $db->prepare("SELECT id FROM car_images WHERE car_id = ? " . CAR_IMAGE_ORDER);
        $st->execute([$carId]);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    } catch (\Throwable $e) { return false; }

    if (!in_array($imageId, $ids, true)) return false;
    $ids = array_values(array_filter($ids, static fn ($i) => $i !== $imageId));
    array_unshift($ids, $imageId);
    return carImagesReorder($db, $carId, $ids)['ok'];
}
