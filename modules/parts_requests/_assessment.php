<?php
/**
 * Shared assessment linkage & display helpers for Workshop Quote Requests
 * (modules/parts_requests/*).
 *
 * Bridges Step 3 (car_assessments: VIP / PDI / MQC / CS) -> Step 4 (workshop_jobs)
 * -> Step 5 (parts_requests), while remaining compatible with legacy
 * quick_assessments links.
 */
require_once __DIR__ . '/../assessments/_schema.php';

if (!function_exists('prAssessmentEnsure')) {

function prAssessmentEnsure(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    wfJobAssessmentMigrate($db);
    dbEnsureColumn($db, 'parts_requests', 'assessment_id', 'INT NULL AFTER quick_assessment_id');

    if (getSetting('parts_requests_ca_backfill_v1', '') !== '1') {
        try {
            $db->exec("
                UPDATE parts_requests pr
                  JOIN workshop_jobs j ON j.id = pr.job_id
                   SET pr.assessment_id = j.assessment_id
                 WHERE pr.assessment_id IS NULL
                   AND j.assessment_id IS NOT NULL
            ");
            $db->prepare("INSERT INTO settings (setting_key, setting_value)
                          VALUES ('parts_requests_ca_backfill_v1', '1')
                          ON DUPLICATE KEY UPDATE setting_value = '1'")->execute();
        } catch (\Throwable $_e) {}
    }
}

/** Human-readable label for a car_assessments.assessment_type value. */
function prAssessmentTypeLabel(?string $type): string
{
    $desk = assessmentDeskByType($type);
    if ($desk) {
        return $desk['short'] . ' — ' . $desk['title'];
    }
    $map = [
        'yard'          => 'Showroom Assessment',
        'pre_departure' => 'Pre-Departure Check',
        'pre_sales'     => 'Pre-Sales Inspection',
    ];
    $t = trim((string)$type);
    return $map[$t] ?? ($t !== '' ? ucwords(str_replace('_', ' ', $t)) : 'Assessment');
}

/** Short badge code + colour for an assessment type. */
function prAssessmentBadge(?string $type): array
{
    $desk = assessmentDeskByType($type);
    if ($desk) {
        return [$desk['short'], $desk['color'], $desk['icon']];
    }
    return ['ASSESS', '#2563eb', 'fa-clipboard-check'];
}

/**
 * Loads full display & client/vehicle prefill details for a car_assessments row.
 */
function prLoadCarAssessment(PDO $db, int $assessmentId): ?array
{
    if ($assessmentId <= 0) return null;
    try {
        assessmentPartyEnsure($db);
        $st = $db->prepare("
            SELECT ca.*,
                   c.make, c.model, c.year, c.registration_number, c.chassis_number,
                   c.owner_name, c.owner_phone, c.owner_email,
                   COALESCE(cl.name, ccl.name, scl.name, c.owner_name)  AS resolved_client_name,
                   COALESCE(cl.phone, ccl.phone, scl.phone, c.owner_phone) AS resolved_client_phone,
                   COALESCE(cl.email, ccl.email, scl.email, c.owner_email) AS resolved_client_email,
                   m.name AS mechanic_name,
                   (SELECT COUNT(*) FROM assessment_items ai
                     WHERE ai.assessment_id = ca.id AND ai.`condition` <> 'good') AS issue_count
              FROM car_assessments ca
              JOIN cars c           ON c.id   = ca.car_id
         LEFT JOIN clients cl       ON cl.id  = ca.client_id
         LEFT JOIN clients ccl      ON ccl.id = c.client_id
         LEFT JOIN clients scl      ON scl.id = c.service_client_id
         LEFT JOIN mechanics m      ON m.id   = ca.mechanic_id
             WHERE ca.id = ?
        ");
        $st->execute([$assessmentId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $row['type_label'] = prAssessmentTypeLabel($row['assessment_type'] ?? '');
        [$short, $color, $icon] = prAssessmentBadge($row['assessment_type'] ?? '');
        $row['badge_short'] = $short;
        $row['badge_color'] = $color;
        $row['badge_icon']  = $icon;
        return $row;
    } catch (\Throwable $e) {
        error_log('prLoadCarAssessment: ' . $e->getMessage());
        return null;
    }
}

/** Loads legacy quick_assessments row when a record was linked to one. */
function prLoadQuickAssessment(PDO $db, int $qaId): ?array
{
    if ($qaId <= 0) return null;
    try {
        $st = $db->prepare("
            SELECT qa.*,
                   COALESCE(NULLIF(qa.client_email,''), cl.email) AS resolved_client_email,
                   COALESCE(c.chassis_number, '') AS resolved_chassis
              FROM quick_assessments qa
         LEFT JOIN clients cl ON cl.id = qa.client_id
         LEFT JOIN cars c     ON c.id  = qa.car_id
             WHERE qa.id = ?
        ");
        $st->execute([$qaId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (\Throwable $e) {
        return null;
    }
}

/** Formats a concise single-line summary for a car_assessments row. */
function prFormatCarAssessmentSummary(array $ca): string
{
    $parts = [$ca['type_label'] ?? prAssessmentTypeLabel($ca['assessment_type'] ?? '')];
    if (!empty($ca['assessment_date'])) {
        $parts[] = fmtDate($ca['assessment_date']);
    }
    if (!empty($ca['overall_status'])) {
        $cond = ucfirst((string)$ca['overall_status']);
        $ic   = (int)($ca['issue_count'] ?? 0);
        $parts[] = $cond . ($ic > 0 ? " ({$ic} issue" . ($ic === 1 ? '' : 's') . ')' : '');
    }
    $veh = trim(($ca['make'] ?? '') . ' ' . ($ca['model'] ?? ''));
    if (!empty($ca['registration_number'])) {
        $veh = trim($veh . ' · ' . strtoupper((string)$ca['registration_number']));
    }
    if ($veh !== '') $parts[] = $veh;
    if (!empty($ca['resolved_client_name'])) {
        $parts[] = (string)$ca['resolved_client_name'];
    }
    return implode(' — ', $parts);
}

}

