<?php
require_once __DIR__ . '/../../includes/functions.php';
requireLogin();
canAccess('car_documents') || redirect(BASE_URL . '/index.php');

$pageTitle = 'Car Documents';
$db        = getDB();

try { $db->exec("CREATE TABLE IF NOT EXISTS car_documents (
    id          INT AUTO_INCREMENT PRIMARY KEY,
    car_id      INT NOT NULL,
    doc_type    VARCHAR(50) NOT NULL DEFAULT 'other',
    title       VARCHAR(255) NOT NULL,
    file_path   VARCHAR(255) NOT NULL,
    file_name   VARCHAR(255),
    file_size   INT,
    mime_type   VARCHAR(100),
    expiry_date DATE NULL,
    notes       TEXT,
    uploaded_by INT NULL,
    created_at  TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_car_id (car_id),
    INDEX idx_expiry (expiry_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"); } catch (\Throwable $_) {}

$filterType = $_GET['type']   ?? '';
$filterExp  = $_GET['expiry'] ?? '';   // expired | soon | ok
// The car: its make (from the list), its name (any words of make, model and
// year, e.g. "BMW X3" or "Prado"), and its chassis number (or registration),
// typed with or without spaces and dashes.
$filterMake = trim((string)($_GET['make'] ?? ''));
$filterName = trim((string)($_GET['q'] ?? ''));
$filterVin  = trim((string)($_GET['chassis'] ?? ''));

// A link that changes one filter and keeps the others.
$qs = static function (array $set = []) use ($filterType, $filterExp, $filterMake, $filterName, $filterVin): string {
    $p = array_merge(['type' => $filterType, 'expiry' => $filterExp, 'make' => $filterMake, 'q' => $filterName, 'chassis' => $filterVin], $set);
    $p = array_filter($p, static fn($v) => $v !== '' && $v !== null);
    return '?' . http_build_query($p);
};
$like = static fn(string $s): string => '%' . addcslashes($s, '%_\\') . '%';

// ── Build query ───────────────────────────────────────────────────────────────
$where  = ['1=1'];
$params = [];
if ($filterType) { $where[] = 'cd.doc_type = ?'; $params[] = $filterType; }
if ($filterMake !== '') { $where[] = 'c.make = ?'; $params[] = $filterMake; }
if ($filterName !== '') {
    // Every word has to be somewhere in the car's make, model or year.
    foreach (preg_split('/\s+/', $filterName) ?: [] as $w) {
        if ($w === '') continue;
        $where[] = "CONCAT_WS(' ', c.make, c.model, c.year) LIKE ?";
        $params[] = $like($w);
    }
}
if ($filterVin !== '') {
    $v = preg_replace('/[\s-]+/', '', $filterVin);
    $where[] = "(REPLACE(REPLACE(c.chassis_number, ' ', ''), '-', '') LIKE ? OR REPLACE(REPLACE(c.registration_number, ' ', ''), '-', '') LIKE ?)";
    $params[] = $like($v);
    $params[] = $like($v);
}
if ($filterExp === 'expired') {
    $where[] = 'cd.expiry_date IS NOT NULL AND cd.expiry_date < CURDATE()';
} elseif ($filterExp === 'soon') {
    $where[] = 'cd.expiry_date IS NOT NULL AND cd.expiry_date >= CURDATE() AND cd.expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)';
} elseif ($filterExp === 'ok') {
    $where[] = '(cd.expiry_date IS NULL OR cd.expiry_date > DATE_ADD(CURDATE(), INTERVAL 30 DAY))';
}
$whereStr = implode(' AND ', $where);

try {
    $docs = $db->prepare("
        SELECT cd.*, c.make, c.model, c.year, c.chassis_number, c.registration_number,
               u.name AS uploaded_by_name
        FROM car_documents cd
        JOIN cars c ON c.id = cd.car_id
        LEFT JOIN users u ON u.id = cd.uploaded_by
        WHERE $whereStr
        ORDER BY cd.created_at DESC
    ");
    $docs->execute($params);
    $docs = $docs->fetchAll();

    // Summary counts for alert bar
    $expired = (int)$db->query("SELECT COUNT(*) FROM car_documents WHERE expiry_date IS NOT NULL AND expiry_date < CURDATE()")->fetchColumn();
    $soon    = (int)$db->query("SELECT COUNT(*) FROM car_documents WHERE expiry_date IS NOT NULL AND expiry_date >= CURDATE() AND expiry_date <= DATE_ADD(CURDATE(), INTERVAL 30 DAY)")->fetchColumn();
} catch (\Throwable $e) {
    $docs = []; $expired = 0; $soon = 0;
}

// The makes that have documents, for the list, and the car names, for the
// suggestions under the name box.
try {
    $makes = $db->query("SELECT c.make, COUNT(*) AS n FROM car_documents cd JOIN cars c ON c.id = cd.car_id
                          WHERE c.make IS NOT NULL AND c.make <> '' GROUP BY c.make ORDER BY c.make")->fetchAll(PDO::FETCH_ASSOC);
    $carNames = $db->query("SELECT DISTINCT TRIM(CONCAT_WS(' ', c.make, c.model)) AS nm FROM car_documents cd JOIN cars c ON c.id = cd.car_id
                             WHERE c.model IS NOT NULL AND c.model <> '' ORDER BY nm LIMIT 400")->fetchAll(PDO::FETCH_COLUMN);
} catch (\Throwable $e) {
    $makes = []; $carNames = [];
}
$carFiltered = $filterMake !== '' || $filterName !== '' || $filterVin !== '';

$docTypes = [
    'logbook'          => ['label' => 'Logbook',               'icon' => 'fa-book',                  'color' => 'primary'],
    'import_entry'     => ['label' => 'Import Entry',           'icon' => 'fa-file-import',           'color' => 'info'],
    'ntsa_inspection'  => ['label' => 'NTSA Inspection',        'icon' => 'fa-clipboard-check',       'color' => 'success'],
    'ntsa_registration'=> ['label' => 'NTSA Registration',      'icon' => 'fa-id-card',               'color' => 'success'],
    'insurance'        => ['label' => 'Insurance',              'icon' => 'fa-shield-halved',         'color' => 'warning'],
    'duty_clearance'   => ['label' => 'Duty Clearance',         'icon' => 'fa-stamp',                 'color' => 'secondary'],
    'purchase_invoice' => ['label' => 'Purchase Invoice',       'icon' => 'fa-file-invoice',          'color' => 'dark'],
    'other'            => ['label' => 'Other',                  'icon' => 'fa-file',                  'color' => 'secondary'],
];

function expiryStatus(?string $date): array {
    if (!$date) return ['', '', ''];
    $days = (int)((strtotime($date) - time()) / 86400);
    if ($days < 0)   return ['danger',  'fa-circle-xmark',   'Expired'];
    if ($days <= 30) return ['warning', 'fa-triangle-exclamation', "Expires in {$days}d"];
    return ['success', 'fa-circle-check', 'Valid'];
}

include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0"><i class="fa fa-folder-open me-2 text-primary"></i>Car Documents</h5>
    <?php if (canWrite('car_documents')): ?>
    <a href="upload.php" class="btn btn-primary btn-sm"><i class="fa fa-upload me-1"></i>Upload Document</a>
    <?php endif; ?>
</div>

<?php if ($expired || $soon): ?>
<div class="row g-3 mb-3">
    <?php if ($expired): ?>
    <div class="col-auto">
        <a href="?expiry=expired" class="text-decoration-none">
            <div class="alert alert-danger py-2 px-3 mb-0 d-flex align-items-center gap-2">
                <i class="fa fa-circle-xmark"></i>
                <span><strong><?= $expired ?></strong> expired document<?= $expired > 1 ? 's' : '' ?></span>
            </div>
        </a>
    </div>
    <?php endif; ?>
    <?php if ($soon): ?>
    <div class="col-auto">
        <a href="?expiry=soon" class="text-decoration-none">
            <div class="alert alert-warning py-2 px-3 mb-0 d-flex align-items-center gap-2">
                <i class="fa fa-triangle-exclamation"></i>
                <span><strong><?= $soon ?></strong> expiring within 30 days</span>
            </div>
        </a>
    </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<!-- Filters -->
<div class="card mb-3">
    <div class="card-body py-2 px-3">
        <?php /* The car: make, name, chassis. One form, sent as an address, so a
                 filtered list can be bookmarked or shared. Autocomplete off: the
                 browser's own memory of other boxes is no help here. */ ?>
        <form method="get" class="row g-2 align-items-end pb-2 mb-2 border-bottom" autocomplete="off">
            <?php if ($filterType): ?><input type="hidden" name="type" value="<?= e($filterType) ?>"><?php endif; ?>
            <?php if ($filterExp): ?><input type="hidden" name="expiry" value="<?= e($filterExp) ?>"><?php endif; ?>
            <div class="col-sm-6 col-lg-3">
                <label class="form-label small mb-1" for="cdMake"><i class="fa fa-car me-1 text-primary"></i>Make</label>
                <select name="make" id="cdMake" class="form-select form-select-sm" onchange="this.form.submit()">
                    <option value="">All makes</option>
                    <?php foreach ($makes as $m): ?>
                    <option value="<?= e($m['make']) ?>" <?= $filterMake === $m['make'] ? 'selected' : '' ?>><?= e($m['make']) ?> (<?= (int)$m['n'] ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-sm-6 col-lg-4">
                <label class="form-label small mb-1" for="cdName"><i class="fa fa-magnifying-glass me-1 text-primary"></i>Car name</label>
                <input type="search" name="q" id="cdName" list="cdNames" class="form-control form-control-sm"
                       value="<?= e($filterName) ?>" placeholder="e.g. BMW X3, Prado, GLE 350">
                <datalist id="cdNames"><?php foreach ($carNames as $nm): ?><option value="<?= e($nm) ?>"><?php endforeach; ?></datalist>
            </div>
            <div class="col-sm-8 col-lg-3">
                <label class="form-label small mb-1" for="cdVin"><i class="fa fa-barcode me-1 text-primary"></i>Chassis number</label>
                <input type="search" name="chassis" id="cdVin" class="form-control form-control-sm" style="text-transform:uppercase"
                       value="<?= e($filterVin) ?>" placeholder="Full or part, or the reg. no.">
            </div>
            <div class="col-sm-4 col-lg-2 d-flex gap-1">
                <button type="submit" class="btn btn-sm btn-primary flex-fill"><i class="fa fa-filter me-1"></i>Filter</button>
                <?php if ($carFiltered): ?>
                <a href="<?= e($qs(['make' => '', 'q' => '', 'chassis' => ''])) ?>" class="btn btn-sm btn-outline-secondary" title="Clear the car filters"><i class="fa fa-xmark"></i></a>
                <?php endif; ?>
            </div>
        </form>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            <div class="d-flex gap-1 flex-wrap">
                <a href="<?= e($qs(['type' => '', 'expiry' => ''])) ?>" class="btn btn-sm <?= !$filterType && !$filterExp ? 'btn-secondary' : 'btn-outline-secondary' ?>">All</a>
                <?php foreach ($docTypes as $key => $dt): ?>
                <a href="<?= e($qs(['type' => $filterType === $key ? '' : $key])) ?>"
                   class="btn btn-sm <?= $filterType === $key ? 'btn-'.$dt['color'] : 'btn-outline-secondary' ?>">
                    <i class="fa <?= $dt['icon'] ?> me-1"></i><?= $dt['label'] ?>
                </a>
                <?php endforeach; ?>
            </div>
            <div class="vr mx-1"></div>
            <div class="d-flex gap-1">
                <a href="<?= e($qs(['expiry' => $filterExp === 'expired' ? '' : 'expired'])) ?>"
                   class="btn btn-sm <?= $filterExp === 'expired' ? 'btn-danger' : 'btn-outline-danger' ?>">Expired</a>
                <a href="<?= e($qs(['expiry' => $filterExp === 'soon' ? '' : 'soon'])) ?>"
                   class="btn btn-sm <?= $filterExp === 'soon' ? 'btn-warning' : 'btn-outline-warning' ?>">Expiring Soon</a>
            </div>
        </div>
    </div>
</div>

<?php if ($carFiltered): ?>
<div class="d-flex flex-wrap align-items-center gap-2 mb-2 small">
    <span class="text-muted"><?= count($docs) ?> document<?= count($docs) === 1 ? '' : 's' ?> for</span>
    <?php if ($filterMake !== ''): ?><a href="<?= e($qs(['make' => ''])) ?>" class="badge rounded-pill text-bg-primary text-decoration-none" title="Remove">Make: <?= e($filterMake) ?> <i class="fa fa-xmark ms-1"></i></a><?php endif; ?>
    <?php if ($filterName !== ''): ?><a href="<?= e($qs(['q' => ''])) ?>" class="badge rounded-pill text-bg-primary text-decoration-none" title="Remove">Name: <?= e($filterName) ?> <i class="fa fa-xmark ms-1"></i></a><?php endif; ?>
    <?php if ($filterVin !== ''): ?><a href="<?= e($qs(['chassis' => ''])) ?>" class="badge rounded-pill text-bg-primary text-decoration-none" title="Remove">Chassis: <?= e(strtoupper($filterVin)) ?> <i class="fa fa-xmark ms-1"></i></a><?php endif; ?>
</div>
<?php endif; ?>

<!-- Documents table -->
<div class="card">
    <div class="card-body p-0">
        <?php if (empty($docs)): ?>
        <?php /* Not a table row: a single wide cell in a sortable table makes
                 DataTables complain about the column count. */ ?>
        <div class="text-center py-5 text-muted">
            <i class="fa fa-folder-open fa-2x mb-2 d-block opacity-25"></i>
            <?= $carFiltered || $filterType || $filterExp ? 'No documents match these filters.' : 'No documents found' ?>
            <?php if ($carFiltered || $filterType || $filterExp): ?>
            <div class="mt-2"><a href="?" class="btn btn-sm btn-outline-secondary">Show all documents</a></div>
            <?php endif; ?>
        </div>
        <?php else: ?>
        <table class="table table-hover align-middle mb-0 datatable" style="font-size:13.5px">
            <thead>
                <tr>
                    <th class="ps-3">Vehicle</th>
                    <th>Document</th>
                    <th>Type</th>
                    <th>Expiry</th>
                    <th>Uploaded</th>
                    <th>Actions</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($docs as $d):
                $dt = $docTypes[$d['doc_type']] ?? $docTypes['other'];
                [$ec, $ei, $el] = expiryStatus($d['expiry_date']);
            ?>
                <tr>
                    <td class="ps-3">
                        <a href="<?= BASE_URL ?>/modules/cars/view.php?id=<?= $d['car_id'] ?>"
                           class="fw-semibold text-decoration-none">
                            <?= e(trim(($d['year'] ? $d['year'] . ' ' : '') . $d['make'] . ' ' . $d['model'])) ?>
                        </a>
                        <div class="text-muted small"><?= e($d['chassis_number']) ?><?= !empty($d['registration_number']) ? ' · ' . e($d['registration_number']) : '' ?></div>
                    </td>
                    <td>
                        <div class="fw-medium"><?= e($d['title']) ?></div>
                        <?php if ($d['notes']): ?>
                        <div class="text-muted small text-truncate" style="max-width:220px"
                             title="<?= e($d['notes']) ?>"><?= e($d['notes']) ?></div>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="badge bg-<?= $dt['color'] ?>-subtle text-<?= $dt['color'] ?> border border-<?= $dt['color'] ?>-subtle"
                              style="font-size:11px">
                            <i class="fa <?= $dt['icon'] ?> me-1"></i><?= $dt['label'] ?>
                        </span>
                    </td>
                    <td>
                        <?php if ($d['expiry_date']): ?>
                        <span class="badge bg-<?= $ec ?>">
                            <i class="fa <?= $ei ?> me-1"></i><?= $el ?>
                        </span>
                        <div class="text-muted small mt-1"><?= fmtDate($d['expiry_date'], 'd M Y') ?></div>
                        <?php else: ?>
                        <span class="text-muted small">—</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <div class="small"><?= e($d['uploaded_by_name'] ?? 'System') ?></div>
                        <div class="text-muted small"><?= fmtDate($d['created_at'], 'd M Y') ?></div>
                    </td>
                    <td>
                        <div class="d-flex gap-1">
                            <a href="download.php?id=<?= $d['id'] ?>"
                               class="btn btn-xs btn-outline-primary" title="Download">
                                <i class="fa fa-download"></i>
                            </a>
                            <a href="download.php?id=<?= $d['id'] ?>&view=1"
                               class="btn btn-xs btn-outline-secondary" target="_blank" title="View">
                                <i class="fa fa-eye"></i>
                            </a>
                            <?php if (canWrite('car_documents')): ?>
                            <form method="POST" action="delete.php" class="d-inline"
                                  onsubmit="return confirm('Delete this document permanently?')">
                                <input type="hidden" name="id" value="<?= $d['id'] ?>">
                                <input type="hidden" name="redirect" value="<?= e($_SERVER['REQUEST_URI']) ?>">
                                <button class="btn btn-xs btn-outline-danger" title="Delete">
                                    <i class="fa fa-trash"></i>
                                </button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
