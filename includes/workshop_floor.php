<?php
/**
 * The workshop floor: which cars are in the workshop right now.
 *
 * A car is on the floor while it is checked in (cars.status = 'in_workshop',
 * set by Check In on its job card, its CS or its assessment) AND a job card for
 * it is still under way (not completed, not cancelled). It leaves the floor
 * when it is checked out or released (cars/workshop.php), or when its last job
 * card is marked complete or cancelled.
 *
 * One definition for every figure and list that says "in the workshop": the
 * admin home, the workshop dashboard, the main system's Workshop dashboard, the
 * GM dashboard, the main dashboard and the Workshop tab of Vehicle Stock, so no
 * two of them can disagree.
 *
 *   wsFloorWhere('c')          SQL condition on a cars alias
 *   wsFloorCount($db)          how many cars are on the floor
 *   wsFloorArrivals($db, 7)    cars that came in over the last N days
 *   wsCarAfterJobClosed(...)   after a job card closes: the car leaves the
 *                              floor once none of its job cards is under way
 */

if (!function_exists('wsFloorWhere')) {

/** The cars on the floor, as a condition on the cars table under $car. */
function wsFloorWhere(string $car = 'c'): string
{
    $car = preg_replace('/[^A-Za-z0-9_]/', '', $car) ?: 'c';
    return "($car.status = 'in_workshop' AND EXISTS (SELECT 1 FROM workshop_jobs wsf
                                                   WHERE wsf.car_id = $car.id
                                                     AND wsf.status NOT IN ('completed','cancelled')))";
}

/**
 * How many cars are on the floor.
 * @param string $extra more conditions on cars c, starting " AND …" (fixed SQL, never user input)
 */
function wsFloorCount(PDO $db, string $extra = ''): int
{
    try {
        return (int)$db->query("SELECT COUNT(*) FROM cars c WHERE " . wsFloorWhere('c') . $extra)->fetchColumn();
    } catch (\Throwable $e) {
        error_log('wsFloorCount: ' . $e->getMessage());
        return 0;
    }
}

/** Cars that came into the workshop over the last $days days: job cards opened, each car once. */
function wsFloorArrivals(PDO $db, int $days = 7): int
{
    try {
        $st = $db->prepare("SELECT COUNT(DISTINCT car_id) FROM workshop_jobs
                             WHERE status <> 'cancelled' AND created_at >= DATE_SUB(CURDATE(), INTERVAL ? DAY)");
        $st->execute([max(1, $days)]);
        return (int)$st->fetchColumn();
    } catch (\Throwable $e) {
        return 0;
    }
}

/**
 * After a job card is completed or cancelled. While another job card for the
 * car is still under way the car stays on the floor; once none is, it is out
 * of the workshop ('completed', as checking it out sets it). A car already
 * sold or delivered is left as it is.
 *
 * @param bool $onlyIfInWorkshop move it only if it was checked in (a cancelled
 *                               job card says nothing about a car never brought in)
 */
function wsCarAfterJobClosed(PDO $db, int $carId, bool $onlyIfInWorkshop = false): void
{
    if ($carId <= 0) return;
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM workshop_jobs WHERE car_id = ? AND status NOT IN ('completed','cancelled')");
        $st->execute([$carId]);
        if ((int)$st->fetchColumn() > 0) return;
        $db->prepare("UPDATE cars SET status = 'completed' WHERE id = ?"
                     . ($onlyIfInWorkshop ? " AND status = 'in_workshop'" : " AND COALESCE(status, '') NOT IN ('sold','delivered')"))
           ->execute([$carId]);
    } catch (\Throwable $e) {
        error_log('wsCarAfterJobClosed: ' . $e->getMessage());
    }
}

}
