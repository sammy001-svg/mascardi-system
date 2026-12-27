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

} // function_exists('qaEnsureSchema')
