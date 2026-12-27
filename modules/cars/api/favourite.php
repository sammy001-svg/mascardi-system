<?php
/**
 * Favourite or unfavourite a car: the heart on a vehicle card.
 *
 * A favourite is personal, the cars somebody wants to keep in sight (the ones
 * a customer keeps asking about, stock to push this month), and it touches
 * nothing about the car, so it needs read access to cars only. Each person's
 * are their own (car_favourites), and the cars page filters on them.
 *
 * POST car_id, csrf_token (or the X-CSRF-Token header footer.php adds to every
 * fetch). Answers JSON: {ok, favourite} or {ok:false, error}.
 */
require_once __DIR__ . '/../../../includes/functions.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

function carFavFail(int $code, string $error): void
{
    http_response_code($code);
    echo json_encode(['ok' => false, 'error' => $error]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') carFavFail(405, 'Use POST.');
if (!isLoggedIn())                          carFavFail(401, 'Your session has ended. Sign in again.');
if (!canAccess('cars'))                     carFavFail(403, 'You cannot open vehicles.');

$token = (string)($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
if ($token === '' || !hash_equals(csrfToken(), $token)) {
    carFavFail(419, 'The page has expired. Reload it and try again.');
}

$id = (int)($_POST['car_id'] ?? 0);
if ($id <= 0) carFavFail(422, 'No car given.');

try {
    $db = getDB();
    $db->exec("CREATE TABLE IF NOT EXISTS car_favourites (
        user_id    INT       NOT NULL,
        car_id     INT       NOT NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (user_id, car_id),
        INDEX idx_car (car_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $st = $db->prepare("SELECT COUNT(*) FROM cars WHERE id = ?");
    $st->execute([$id]);
    if (!(int)$st->fetchColumn()) carFavFail(404, 'That car is no longer in the system.');

    $uid = (int)authUser()['id'];
    $has = $db->prepare("SELECT 1 FROM car_favourites WHERE user_id = ? AND car_id = ?");
    $has->execute([$uid, $id]);
    if ($has->fetchColumn()) {
        $db->prepare("DELETE FROM car_favourites WHERE user_id = ? AND car_id = ?")->execute([$uid, $id]);
        $fav = false;
    } else {
        $db->prepare("INSERT IGNORE INTO car_favourites (user_id, car_id) VALUES (?, ?)")->execute([$uid, $id]);
        $fav = true;
    }
    echo json_encode(['ok' => true, 'favourite' => $fav]);
} catch (\Throwable $e) {
    error_log('car favourite: ' . $e->getMessage());
    carFavFail(500, 'The favourite could not be saved. Try again.');
}
