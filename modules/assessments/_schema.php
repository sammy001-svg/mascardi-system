<?php
/**
 * Keeps the assessment_type column able to hold what the forms can submit.
 *
 * add.php and edit.php have offered 'client_service' and 'yard' for a while,
 * but the only migration that ever touched this column
 * (database/migrations/phase4_assessment_types.sql) left the ENUM at
 * pre_departure/arrival/workshop/pre_sales/pre_delivery. Saving a Client
 * Service or Showroom assessment therefore stored an empty string on a lenient
 * server and failed outright on a strict one — and either way the record was
 * lost to every filter that asks for it by name.
 *
 * Widening is additive: no existing value is dropped, so running this against
 * a database that is already wide enough costs one no-op ALTER and nothing
 * else. It is guarded because a database user without ALTER rights must not
 * bring the page down over it.
 */

/** The ENUM every assessment form can produce, in the order the column holds. */
function assessmentTypeColumn(): string
{
    return "ENUM('pre_departure','arrival','workshop','pre_sales',"
         . "'pre_delivery','client_service','yard')";
}

/** Widen assessment_type once per process, quietly, if it needs it. */
function assessmentTypesEnsure(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    try {
        $col = $db->query("SHOW COLUMNS FROM car_assessments LIKE 'assessment_type'")
                  ->fetch(PDO::FETCH_ASSOC);
        if (!$col) return;
        // Already able to hold both of the newer kinds? Then leave it alone.
        if (strpos($col['Type'], "'client_service'") !== false
            && strpos($col['Type'], "'yard'") !== false) return;

        $db->exec("ALTER TABLE car_assessments MODIFY COLUMN assessment_type "
                  . assessmentTypeColumn() . " NOT NULL DEFAULT 'arrival'");
    } catch (\Throwable $e) {
        // A read-only or restricted database user: the forms still work for the
        // kinds the column already holds, which is better than a blank page.
    }
}
