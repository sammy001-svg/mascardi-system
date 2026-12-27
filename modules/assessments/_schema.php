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
         . "'pre_delivery','client_service','yard','insurance')";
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
        // Already able to hold all supported kinds? Then leave it alone.
        if (strpos($col['Type'], "'client_service'") !== false
            && strpos($col['Type'], "'yard'") !== false
            && strpos($col['Type'], "'insurance'") !== false) return;

        $db->exec("ALTER TABLE car_assessments MODIFY COLUMN assessment_type "
                  . assessmentTypeColumn() . " NOT NULL DEFAULT 'arrival'");
    } catch (\Throwable $e) {
        // A read-only or restricted database user: the forms still work for the
        // kinds the column already holds, which is better than a blank page.
    }
}

/**
 * Lets an assessment remember the service booking it was raised from.
 *
 * Step 2 of the workshop's nine is the service booking and step 3 is the
 * assessment, but `car_assessments` had nowhere to record which booking sent
 * the vehicle in. Without it the chain could only ever run forwards: a booking
 * could offer a link to a new assessment, but the assessment could not say
 * where it came from, and the booking could not show what the inspection
 * found. One nullable column carries both directions.
 *
 * Guarded and additive, like assessmentTypesEnsure() above — a database user
 * without ALTER rights must not take the assessment forms down over it.
 */
function assessmentBookingEnsure(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    try {
        $col = $db->query("SHOW COLUMNS FROM car_assessments LIKE 'booking_id'")
                  ->fetch(PDO::FETCH_ASSOC);
        if ($col) return;
        $db->exec("ALTER TABLE car_assessments ADD COLUMN booking_id INT NULL AFTER car_id");
        try { $db->exec("CREATE INDEX idx_ca_booking ON car_assessments (booking_id)"); }
        catch (\Throwable $_e) {}
    } catch (\Throwable $e) {
        error_log('assessmentBookingEnsure: ' . $e->getMessage());
    }
}

/**
 * Lets an assessment say whose vehicle it is and who the work is billed to.
 *
 * An assessment has always pointed at a car and nothing else, and the car was
 * expected to answer every other question: who owns it, who pays, whose name
 * goes on the document. It cannot. A vehicle changes hands -- a client car is
 * traded in, a yard car is sold -- and `cars.car_type` changes with it, so an
 * assessment carried out for a customer in March reads as an internal
 * inspection by September, and the printed record of what was agreed with that
 * customer quietly loses their name.
 *
 * Two nullable columns pin it at the time of inspection:
 *
 *   client_id  the customer this was carried out for, or NULL when the yard
 *              is inspecting its own stock
 *   bill_to    'client' or 'internal' -- kept separately rather than inferred
 *              from client_id, because a vehicle held on sale-on-behalf is a
 *              client's car that the yard still pays for
 *
 * Existing rows get NULL for both, which reads as "nobody recorded it" rather
 * than as a wrong answer; the pages fall back to the car as they always did.
 *
 * Guarded and additive, like the two above.
 */
function assessmentPartyEnsure(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    try {
        $have = $db->query("SHOW COLUMNS FROM car_assessments LIKE 'client_id'")
                   ->fetch(PDO::FETCH_ASSOC);
        if (!$have) {
            $db->exec("ALTER TABLE car_assessments ADD COLUMN client_id INT NULL AFTER car_id");
            try { $db->exec("CREATE INDEX idx_ca_client ON car_assessments (client_id)"); }
            catch (\Throwable $_e) {}
        }
        $have = $db->query("SHOW COLUMNS FROM car_assessments LIKE 'bill_to'")
                   ->fetch(PDO::FETCH_ASSOC);
        if (!$have) {
            $db->exec("ALTER TABLE car_assessments ADD COLUMN bill_to VARCHAR(16) NULL AFTER client_id");
        }
    } catch (\Throwable $e) {
        error_log('assessmentPartyEnsure: ' . $e->getMessage());
    }
}

/**
 * Who an assessment is for, resolved once, for every page that shows it.
 *
 * Reads what was recorded at the time where there is anything recorded, and
 * falls back to the vehicle for the rows written before the columns existed.
 * Returns the party as a document would name them:
 *
 *   kind     'client' or 'internal'
 *   name, phone, email, kra   whoever is billed
 *   label    what to print above the block
 *
 * The internal case is deliberately filled from company settings rather than
 * left blank: an assessment of the yard's own stock is still billed to
 * somebody, and that somebody is the yard.
 */
function assessmentParty(PDO $db, array $row): array
{
    $billTo = $row['bill_to'] ?? null;
    $clientId = (int)($row['client_id'] ?? 0);

    // Rows written before the columns existed: ask the vehicle, as before.
    if ($billTo === null || $billTo === '') {
        $type   = $row['car_type'] ?? '';
        $billTo = ($type === 'client' || $type === 'sale_on_behalf') ? 'client' : 'internal';
        if (!$clientId) {
            $clientId = (int)($row['car_client_id'] ?? 0) ?: (int)($row['service_client_id'] ?? 0);
        }
    }

    if ($billTo === 'client') {
        if ($clientId) {
            try {
                $st = $db->prepare("SELECT name, phone, email, kra_pin, id_number FROM clients WHERE id = ?");
                $st->execute([$clientId]);
                if ($c = $st->fetch(PDO::FETCH_ASSOC)) {
                    return ['kind' => 'client', 'label' => 'Client', 'id' => $clientId,
                            'name' => $c['name'], 'phone' => $c['phone'], 'email' => $c['email'],
                            'kra' => $c['kra_pin'], 'id_number' => $c['id_number']];
                }
            } catch (\Throwable $e) {}
        }
        // A client car whose client record was detached still has the owner's
        // details on the vehicle itself. Better a name than an empty box.
        return ['kind' => 'client', 'label' => 'Client', 'id' => $clientId,
                'name' => $row['owner_name'] ?? '', 'phone' => $row['owner_phone'] ?? '',
                'email' => $row['owner_email'] ?? '', 'kra' => '', 'id_number' => ''];
    }

    return ['kind' => 'internal', 'label' => 'Billed to', 'id' => 0,
            'name'  => getSetting('company_name',  'Mascardi Ventures Limited'),
            'phone' => getSetting('company_phone', ''),
            'email' => getSetting('company_email', ''),
            'kra'   => getSetting('company_pin',   getSetting('kra_pin', '')),
            'id_number' => ''];
}

/**
 * The table that holds photographs taken during an assessment.
 *
 * An assessment is a statement about the condition of somebody else's vehicle,
 * and until now it was words only: "front bumper — minor damage" with nothing
 * to show what that meant. When the customer disagrees weeks later there is
 * nothing to point at. Photographs taken at the moment of inspection are the
 * evidence, which is why the workshop asked for them to be uploaded *and*
 * takeable on the spot with the device's own camera.
 *
 * Deliberately shaped like `car_images`, which the vehicle photographs already
 * use: same column names, same uploads/ layout, same derivative sizes. That
 * means includes/images.php works on these unchanged and there is one image
 * pipeline in the system rather than two.
 *
 * `item_id` is nullable and points at an assessment_items row, so a photograph
 * can be attached to the specific part it is evidence for rather than to the
 * assessment at large.
 */
function assessmentImagesEnsure(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    try {
        $db->exec("
            CREATE TABLE IF NOT EXISTS assessment_images (
                id            INT AUTO_INCREMENT PRIMARY KEY,
                assessment_id INT NOT NULL,
                item_id       INT NULL,
                file_path     VARCHAR(255) NOT NULL,
                caption       VARCHAR(255) NULL,
                source        ENUM('upload','camera') NOT NULL DEFAULT 'upload',
                sort_order    INT NOT NULL DEFAULT 0,
                created_by    INT NULL,
                created_at    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                KEY idx_ai_assessment (assessment_id),
                KEY idx_ai_item (item_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (\Throwable $e) {
        error_log('assessmentImagesEnsure: ' . $e->getMessage());
    }
}

/** The order photographs are shown in, everywhere, so two pages never disagree. */
const ASSESSMENT_IMAGE_ORDER = 'ORDER BY sort_order ASC, id ASC';

/**
 * The photographs attached to an assessment, oldest-first within sort order.
 *
 * Returns [] rather than throwing when the table is not there yet, so a page
 * that shows photographs still renders on a database the migration has not
 * reached.
 */
function assessmentImages(PDO $db, int $assessmentId): array
{
    if ($assessmentId <= 0) return [];
    try {
        $st = $db->prepare("SELECT id, item_id, file_path, caption, source, sort_order
                              FROM assessment_images
                             WHERE assessment_id = ? " . ASSESSMENT_IMAGE_ORDER);
        $st->execute([$assessmentId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return [];
    }
}

/**
 * Stores the photographs submitted with an assessment form.
 *
 * Takes the whole $_FILES entry for the field, so one call handles however many
 * the inspector attached. Every file goes through handleUpload(), which is what
 * already verifies that the bytes are really an image rather than trusting the
 * extension — a photograph taken with the camera arrives by exactly the same
 * route as one chosen from disk, so there is no second, laxer path into the
 * uploads folder.
 *
 * A file that will not store does not lose the assessment: the failure is
 * collected and returned, and the caller shows it alongside the saved record.
 *
 * @return string[] human-readable problems, empty when everything stored
 */
function assessmentImagesSave(PDO $db, int $assessmentId, array $files,
                              array $captions = [], array $sources = [],
                              ?int $userId = null): array
{
    $problems = [];
    if ($assessmentId <= 0 || empty($files['name']) || !is_array($files['name'])) {
        return $problems;
    }

    assessmentImagesEnsure($db);
    $dir = BASE_PATH . '/uploads/assessments';

    // Carry on from whatever is already attached, so photographs added on a
    // later edit sit after the ones taken on the day rather than among them.
    $next = 0;
    try {
        $st = $db->prepare("SELECT COALESCE(MAX(sort_order), -1) + 1 FROM assessment_images WHERE assessment_id = ?");
        $st->execute([$assessmentId]);
        $next = (int)$st->fetchColumn();
    } catch (\Throwable $e) {}

    $ins = $db->prepare("INSERT INTO assessment_images
                            (assessment_id, file_path, caption, source, sort_order, created_by)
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

            // The same derivative sizes the vehicle photographs use, so the
            // gallery and the lightbox can ask for a width instead of pulling a
            // 3‑megapixel original into a 160px box.
            try {
                require_once BASE_PATH . '/includes/images.php';
                imgDerive('assessments', $stored, false);
            } catch (\Throwable $e) {
                error_log('assessment image derive: ' . $e->getMessage());
            }

            $src = ($sources[$i] ?? '') === 'camera' ? 'camera' : 'upload';
            $cap = trim((string)($captions[$i] ?? ''));
            $ins->execute([
                $assessmentId, $stored, $cap !== '' ? mb_substr($cap, 0, 255) : null,
                $src, $next++, $userId,
            ]);
        } catch (\Throwable $e) {
            $problems[] = ($name !== '' ? $name . ': ' : '') . $e->getMessage();
        }
    }

    return $problems;
}


/* ────────────────────────────────────────────────────────────────────────────
   The four assessment desks
   ──────────────────────────────────────────────────────────────────────────── */

/**
 * The five checks the workshop carries out, under the floor's own names.
 * Each has its own page (vip.php, pdi.php, mqc.php, cs.php, insurance.php)
 * that opens the assessment form locked to that one type.
 *
 * code => [type (car_assessments.assessment_type), short, title, icon, colour, page, blurb]
 */
function assessmentDesks(): array
{
    return [
        'vip'       => ['type' => 'arrival',        'short' => 'VIP',       'title' => 'Vehicle Intake Protocol',
                        'icon' => 'fa-anchor',              'color' => '#0284c7', 'page' => 'vip.php',
                        'blurb' => 'Record the vehicle\'s condition as it arrives for service.'],
        'pdi'       => ['type' => 'pre_delivery',   'short' => 'PDI',       'title' => 'Pre-Delivery Inspection',
                        'icon' => 'fa-flag-checkered',      'color' => '#16a34a', 'page' => 'pdi.php',
                        'blurb' => 'Final inspection before the vehicle is handed back.'],
        'mqc'       => ['type' => 'workshop',       'short' => 'MQC',       'title' => 'Mechanical Quality Check',
                        'icon' => 'fa-screwdriver-wrench',  'color' => '#0f766e', 'page' => 'mqc.php',
                        'blurb' => 'Mechanical check of the work carried out in the workshop.'],
        'cs'        => ['type' => 'client_service', 'short' => 'CS',        'title' => 'Client Service Assessment',
                        'icon' => 'fa-user-check',          'color' => '#7c3aed', 'page' => 'cs.php',
                        'blurb' => 'The quick check of the client\'s car, printed with the full Terms of Business for the client to sign.'],
        'insurance' => ['type' => 'insurance',      'short' => 'Insurance', 'title' => 'Insurance Assessment',
                        'icon' => 'fa-shield-halved',       'color' => '#e11d48', 'page' => 'insurance.php',
                        'blurb' => 'Condition, accident, or policy assessment for insurance cover or claims.'],
    ];
}

/** One desk by code ('vip', 'pdi', 'mqc', 'cs', 'insurance'), or null. */
function assessmentDesk(?string $code): ?array
{
    $code = strtolower(trim((string)$code));
    $all  = assessmentDesks();
    return isset($all[$code]) ? ['code' => $code] + $all[$code] : null;
}

/** Reverse lookup: DB assessment_type ('arrival', etc.) -> desk array, or null. */
function assessmentDeskByType(?string $type): ?array
{
    $type = trim((string)$type);
    foreach (assessmentDesks() as $code => $desk) {
        if ($desk['type'] === $type) {
            return ['code' => $code] + $desk;
        }
    }
    return null;
}

/**
 * Renders the modal popup asking the user which assessment page to open:
 * VIP, PDI, MQC, CS, or Insurance. Links carry booking/car/client context so
 * the target page autofills client name and vehicle details automatically.
 */
function assessmentPickerModal(array $opts = []): string
{
    $modalId   = $opts['id'] ?? 'assessTypeModal';
    $bookingId = (int)($opts['booking_id'] ?? 0);
    $carId     = (int)($opts['car_id'] ?? 0);
    $clientId  = (int)($opts['client_id'] ?? 0);
    $bNum      = trim((string)($opts['booking_number'] ?? ''));
    $cName     = trim((string)($opts['client_name'] ?? ''));
    $vLabel    = trim((string)($opts['vehicle_label'] ?? ''));
    $vReg      = trim((string)($opts['vehicle_reg'] ?? ''));
    $doneMap   = (array)($opts['done_counts'] ?? []);
    $showYard  = !empty($opts['show_yard']);

    $qsParams = [];
    if ($bookingId > 0) $qsParams['booking_id'] = $bookingId;
    if ($carId > 0)     $qsParams['car_id']     = $carId;
    if ($clientId > 0)  $qsParams['client_id']  = $clientId;
    $qs = $qsParams ? '?' . http_build_query($qsParams) : '';

    $desks = assessmentDesks();
    ob_start();
    ?>
<style>
#<?= e($modalId) ?> .modal-content {
    background: var(--wk-surface, var(--surface, #ffffff)) !important;
    color: var(--wk-ink, var(--text, #0f172a));
    border: 1px solid var(--wk-line, var(--border, #e2e8f0)) !important;
    opacity: 1 !important;
}
#<?= e($modalId) ?> .modal-content::before,
#<?= e($modalId) ?> .modal-content::after {
    content: none !important;
    display: none !important;
}
.assess-pick-ctx {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 10px 18px;
    padding: 10px 14px;
    border-radius: 10px;
    background: var(--surface-alt, #f8fafc);
    border: 1px solid var(--border, #e2e8f0);
    font-size: 13px;
}
.assess-desk-card {
    display: flex;
    flex-direction: column;
    gap: 8px;
    height: 100%;
    padding: 16px;
    border-radius: 12px;
    border: 1.5px solid var(--border, #e2e8f0);
    background: var(--surface, #ffffff);
    color: var(--text, #0f172a);
    text-decoration: none;
    transition: border-color .16s ease, transform .16s ease, box-shadow .16s ease, background .16s ease;
}
.assess-desk-card:hover {
    border-color: var(--desk-color, #2563eb);
    background: var(--surface-alt, #f8fafc);
    color: var(--text, #0f172a);
    transform: translateY(-2px);
    box-shadow: 0 8px 20px rgba(15, 23, 42, .12);
}
.assess-desk-code {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 700;
    letter-spacing: .4px;
    color: #fff;
    background: var(--desk-color, #2563eb);
}
.assess-desk-title {
    font-size: 14.5px;
    font-weight: 700;
    line-height: 1.25;
}
.assess-desk-blurb {
    font-size: 12.5px;
    color: var(--text-2, #64748b);
    line-height: 1.45;
    margin-top: auto;
}
.assess-desk-arrow {
    color: var(--text-3, #94a3b8);
    transition: transform .16s ease, color .16s ease;
}
.assess-desk-card:hover .assess-desk-arrow {
    color: var(--desk-color, #2563eb);
    transform: translateX(3px);
}
</style>
<div class="modal fade" id="<?= e($modalId) ?>" tabindex="-1" aria-labelledby="<?= e($modalId) ?>Label" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title mb-0" id="<?= e($modalId) ?>Label">
                        <i class="fa fa-clipboard-check me-2 text-primary"></i>Select Assessment Type
                    </h5>
                    <div class="text-muted small mt-1">
                        <?= $bookingId ? 'Choose which assessment page to open — client and vehicle details will populate automatically.' : 'Choose which assessment desk to open.' ?>
                    </div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <?php if ($bookingId || $cName || $vLabel || $vReg): ?>
                <div class="assess-pick-ctx mb-3">
                    <?php if ($bNum): ?>
                    <span><i class="fa fa-calendar-check text-primary me-1"></i><strong><?= e($bNum) ?></strong></span>
                    <?php endif; ?>
                    <?php if ($cName): ?>
                    <span><i class="fa fa-user text-primary me-1"></i><?= e($cName) ?></span>
                    <?php endif; ?>
                    <?php if ($vLabel || $vReg): ?>
                    <span>
                        <i class="fa fa-car text-primary me-1"></i><?= e($vLabel ?: 'Vehicle') ?>
                        <?php if ($vReg): ?><span class="badge bg-dark ms-1"><?= e(strtoupper($vReg)) ?></span><?php endif; ?>
                    </span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <div class="row g-3">
                    <?php foreach ($desks as $code => $desk):
                        $doneCount = (int)($doneMap[$desk['type']] ?? 0);
                        $href = BASE_URL . '/modules/assessments/' . $desk['page'] . $qs;
                    ?>
                    <div class="col-sm-6">
                        <a href="<?= e($href) ?>" class="assess-desk-card" style="--desk-color:<?= e($desk['color']) ?>">
                            <div class="d-flex align-items-center justify-content-between gap-2">
                                <span class="assess-desk-code">
                                    <i class="fa <?= e($desk['icon']) ?>"></i>
                                    <?= e($desk['short']) ?>
                                </span>
                                <div class="d-flex align-items-center gap-2">
                                    <?php if ($doneCount > 0): ?>
                                    <span class="badge bg-success-subtle text-success border border-success-subtle" style="font-size:11px">
                                        <i class="fa fa-check me-1"></i><?= $doneCount ?> done
                                    </span>
                                    <?php endif; ?>
                                    <i class="fa fa-arrow-right assess-desk-arrow"></i>
                                </div>
                            </div>
                            <div class="assess-desk-title"><?= e($desk['title']) ?></div>
                            <div class="assess-desk-blurb"><?= e($desk['blurb']) ?></div>
                        </a>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="modal-footer justify-content-between">
                <?php if ($showYard): ?>
                <a href="<?= BASE_URL . '/modules/assessments/add.php' . ($qs ? $qs . '&' : '?') . 'type=yard' ?>"
                   class="btn btn-sm btn-outline-secondary">
                    <i class="fa fa-warehouse me-1"></i>Showroom Assessment
                </a>
                <?php else: ?>
                <span class="text-muted small"><i class="fa fa-magic me-1"></i>Each assessment opens on its dedicated page.</span>
                <?php endif; ?>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
            </div>
        </div>
    </div>
</div>
    <?php
    return ob_get_clean();
}

