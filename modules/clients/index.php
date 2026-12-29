<?php
/**
 * The client list.
 *
 * Every client with what they mean to the company at a glance: how to reach
 * them, their cars and visits, what they have spent with us and what they owe
 * (and whether any of it is overdue), and their portal. Filters for the
 * questions asked most (who owes us, who is overdue, who has not been in for
 * six months, who is new), a search, a sort, and the list as a spreadsheet.
 *
 * The money comes from caRegister() (_register.php), worked out by the same
 * rules as each client's account page.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_register.php';
requireLogin();
canAccess('clients') || die('Access denied.');
$pageTitle = 'Clients';
$db = getDB();

// ── Backfill: delivered leads that never became clients ──────────────────────
// Conversion on delivery was added later, so buyers delivered before that are
// still only CRM leads — the front desk has to re-register them and their
// vehicle on the next service visit. This finds and converts them.
//
// Everything here is optional extra on top of the normal client list, so it is
// fully guarded: a missing helper file, an older auth.php without isSuperAdmin(),
// or an install with no crm_leads table must never take this page down.
$convertHelperReady = false;
try {
    $__h = __DIR__ . '/../crm/crm_helpers.php';
    if (is_file($__h)) { require_once $__h; }
    $convertHelperReady = function_exists('crmDeliverLeadToClient');
} catch (\Throwable $_) { $convertHelperReady = false; }

// Older deployments may not have isSuperAdmin() yet.
$canConvert = function_exists('isSuperAdmin') ? isSuperAdmin() : hasRole('admin');

$unconvertedDelivered = 0;
if ($convertHelperReady) {
    try {
        $unconvertedDelivered = (int)$db->query("
            SELECT COUNT(*) FROM crm_leads
            WHERE stage = 'delivered'
              AND (client_id IS NULL OR client_id = 0)
              AND name IS NOT NULL AND name <> ''
        ")->fetchColumn();
    } catch (\Throwable $_) { $unconvertedDelivered = 0; }
}

// POST only — verifyCsrf() ignores GET, and this creates client records in bulk.
if ($_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['action'] ?? '') === 'convert_delivered'
    && $unconvertedDelivered > 0 && $canConvert && $convertHelperReady) {
    verifyCsrf();
    $made = 0; $cars = 0; $failed = 0;
    try {
        $rows = $db->query("
            SELECT * FROM crm_leads
            WHERE stage = 'delivered'
              AND (client_id IS NULL OR client_id = 0)
              AND name IS NOT NULL AND name <> ''
            ORDER BY id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $row) {
            // Reuses the same helper as live deliveries, so an existing customer
            // is matched on phone/email instead of being duplicated.
            $cid = crmDeliverLeadToClient($db, $row);
            if ($cid) { $made++; if (!empty($row['pinned_car_id'])) $cars++; }
            else      { $failed++; }
        }

        logActivity('update', 'clients', 0,
            "Backfill: converted {$made} delivered lead(s) to clients ({$cars} vehicle(s) registered)");

        $msg = "{$made} delivered lead(s) converted to clients";
        if ($cars)   $msg .= ", {$cars} vehicle(s) registered to them";
        if ($failed) {
            $why  = function_exists('crmLastConvertError') ? crmLastConvertError() : '';
            $msg .= ". {$failed} could not be converted"
                  . ($why ? ' — last error: ' . $why : ' (missing name or contact details)');
        }
        setFlash($failed ? 'warning' : 'success', $msg . '.');
    } catch (\Throwable $e) {
        error_log('clients convert_delivered: ' . $e->getMessage());
        setFlash('error', 'Conversion failed: ' . $e->getMessage());
    }
    redirect(BASE_URL . '/modules/clients/index.php');
}

// ── Everyone, with their figures ─────────────────────────────────────────────
$R      = caRegister($db);
$today  = (string)cpVal($db, "SELECT CURDATE()", [], date('Y-m-d'));
$month1 = substr($today, 0, 8) . '01';
$sixMo  = date('Y-m-d', strtotime($today . ' -6 months'));
$lastSeen = static fn(array $r): ?string => max((string)$r['last_visit'], (string)$r['last_payment']) ?: null;

$filters = [
    'all'      => ['All clients', 'fa-users', static fn($r) => true],
    'owing'    => ['Owe money', 'fa-scale-balanced', static fn($r) => $r['owed'] > 0.5],
    'overdue'  => ['Overdue', 'fa-triangle-exclamation', static fn($r) => $r['overdue'] > 0.5],
    'portal'   => ['Portal active', 'fa-globe', static fn($r) => $r['portal'] === 'active'],
    'noportal' => ['No portal', 'fa-user-slash', static fn($r) => $r['portal'] !== 'active'],
    'dormant'  => ['Not seen in 6 months', 'fa-moon', static fn($r) => ($lastSeen($r) ?? substr($r['created_at'], 0, 10)) < $sixMo],
    'new'      => ['New this month', 'fa-star', static fn($r) => substr($r['created_at'], 0, 10) >= $month1],
];
$f = isset($filters[$_GET['f'] ?? '']) ? $_GET['f'] : 'all';
$q = trim((string)($_GET['q'] ?? ''));
$sorts = ['new' => 'Newest first', 'name' => 'Name A–Z', 'owed' => 'Owe the most', 'spent' => 'Spent the most', 'visit' => 'Seen most recently'];
$sort = isset($sorts[$_GET['sort'] ?? '']) ? $_GET['sort'] : 'new';

$counts = [];
foreach ($filters as $k => [, , $fn]) $counts[$k] = count(array_filter($R, $fn));

$rows = array_filter($R, $filters[$f][2]);
if ($q !== '') {
    $qn = mb_strtolower($q); $qd = preg_replace('/\D+/', '', $q);
    $rows = array_filter($rows, static function ($r) use ($qn, $qd) {
        if (str_contains(mb_strtolower($r['name']), $qn) || str_contains(mb_strtolower($r['email']), $qn) || str_contains(mb_strtolower($r['id_number']), $qn)) return true;
        if (strlen($qd) >= 3) {
            $pd = preg_replace('/\D+/', '', $r['phone']);
            if (str_contains($pd, $qd) || str_contains($pd, ltrim($qd, '0')) || ($qd[0] === '0' && str_contains($pd, '254' . substr($qd, 1)))) return true;
        }
        return false;
    });
}
uasort($rows, match ($sort) {
    'name'  => static fn($a, $b) => strcasecmp($a['name'], $b['name']),
    'owed'  => static fn($a, $b) => $b['owed'] <=> $a['owed'],
    'spent' => static fn($a, $b) => $b['spent'] <=> $a['spent'],
    'visit' => static fn($a, $b) => strcmp((string)$lastSeen($b), (string)$lastSeen($a)),
    default => static fn($a, $b) => strcmp($b['created_at'], $a['created_at']) ?: $b['id'] <=> $a['id'],
});

// ── The list as a spreadsheet ────────────────────────────────────────────────
if (($_GET['format'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="clients-' . $f . '-' . $today . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Client no.', 'Name', 'Phone', 'E-mail', 'ID number', 'Status', 'Portal', 'Cars', 'Bookings', 'Invoices',
                   'Last visit', 'Last payment', 'Spent with us', 'Owed', 'Overdue', 'Client since']);
    foreach ($rows as $r) {
        fputcsv($out, ['CL-' . str_pad((string)$r['id'], 5, '0', STR_PAD_LEFT), $r['name'], $r['phone'], $r['email'], $r['id_number'], $r['status'],
                       ['active' => 'Active', 'nopw' => 'No password', 'off' => 'Off'][$r['portal']], $r['cars'], $r['bookings'], $r['invoices'],
                       $r['last_visit'], $r['last_payment'], round($r['spent'], 2), round($r['owed'], 2), round($r['overdue'], 2), substr($r['created_at'], 0, 10)]);
    }
    fclose($out);
    exit;
}

$per   = 40;
$total = count($rows);
$pages = max(1, (int)ceil($total / $per));
$page  = min($pages, max(1, (int)($_GET['page'] ?? 1)));
$shown = array_slice($rows, ($page - 1) * $per, $per, true);

$sumSpent = array_sum(array_column($R, 'spent'));
$sumOwed  = array_sum(array_map(static fn($r) => max(0, $r['owed']), $R));
$sumOver  = array_sum(array_column($R, 'overdue'));
$k   = static fn($v) => number_format((float)$v);
$url = static function (array $set = []) use ($f, $q, $sort): string {
    $p = array_merge(['f' => $f, 'q' => $q, 'sort' => $sort], $set);
    $p = array_filter($p, static fn($v, $key) => $v !== '' && $v !== null && !($key === 'f' && $v === 'all') && !($key === 'sort' && $v === 'new') && !($key === 'page' && (int)$v === 1), ARRAY_FILTER_USE_BOTH);
    return 'index.php' . ($p ? '?' . http_build_query($p) : '');
};
$waDigits = static function (string $phone): string {
    $d = preg_replace('/\D+/', '', $phone);
    return str_starts_with($d, '0') ? '254' . substr($d, 1) : $d;
};

$pageStyles = ['client_account.css'];
include __DIR__ . '/../../includes/header.php';
?>
<div class="acx">

<section class="acx-hero sm">
    <div class="acx-hero-top">
        <div class="acx-who">
            <div class="acx-name">
                <h1>Clients</h1>
                <div class="acx-tags">
                    <span class="acx-tag"><i class="fa fa-users"></i><?= $k(count($R)) ?> client<?= count($R) === 1 ? '' : 's' ?></span>
                    <span class="acx-tag ok"><i class="fa fa-globe"></i><?= $k($counts['portal']) ?> on the portal</span>
                    <?php if ($counts['new']): ?><span class="acx-tag"><i class="fa fa-star"></i><?= $k($counts['new']) ?> new this month</span><?php endif; ?>
                </div>
            </div>
        </div>
        <div class="acx-acts">
            <?php if (canWrite('clients')): ?><a href="add.php" class="acx-btn gold"><i class="fa fa-user-plus"></i>New client</a><?php endif; ?>
            <a href="debtors.php" class="acx-btn"><i class="fa fa-scale-balanced"></i>Debtors &amp; collections</a>
            <a href="<?= e($url(['format' => 'csv'])) ?>" class="acx-btn icon" title="Download this list as a spreadsheet"><i class="fa fa-file-excel"></i></a>
        </div>
    </div>
    <div class="acx-figs">
        <div class="acx-fig spent">
            <small><i class="fa fa-sack-dollar"></i>Spent with us</small>
            <b><span class="cur">KES</span><?= $k($sumSpent) ?></b>
            <span>By all clients, all time</span>
        </div>
        <div class="acx-fig owed <?= $sumOwed > 0.5 ? 'has' : 'clear' ?>">
            <small><i class="fa fa-scale-balanced"></i>Owed to us</small>
            <b><span class="cur">KES</span><?= $k($sumOwed) ?></b>
            <span><?= $k($counts['owing']) ?> client<?= $counts['owing'] === 1 ? '' : 's' ?> with a balance</span>
        </div>
        <div class="acx-fig">
            <small><i class="fa fa-triangle-exclamation"></i>Overdue</small>
            <b><span class="cur">KES</span><?= $k($sumOver) ?></b>
            <span><?php if ($counts['overdue']): ?><a href="debtors.php?bucket=overdue" class="text-reset"><?= $k($counts['overdue']) ?> client<?= $counts['overdue'] === 1 ? '' : 's' ?> overdue →</a><?php else: ?>Nothing overdue<?php endif; ?></span>
        </div>
        <div class="acx-fig">
            <small><i class="fa fa-moon"></i>Not seen in 6 months</small>
            <b><?= $k($counts['dormant']) ?></b>
            <span><a href="<?= e($url(['f' => 'dormant', 'page' => 1])) ?>" class="text-reset">Worth a call to bring them back →</a></span>
        </div>
    </div>
</section>

<?php if ($unconvertedDelivered > 0): ?>
<div class="acx-panel acx-pb d-flex align-items-center justify-content-between flex-wrap gap-2" style="border-left:4px solid #0ea5e9">
    <span class="small">
        <i class="fa fa-user-plus me-1 text-info"></i>
        <strong><?= $unconvertedDelivered ?></strong> delivered lead<?= $unconvertedDelivered !== 1 ? 's are' : ' is' ?>
        not yet in your client list. Converting <?= $unconvertedDelivered !== 1 ? 'them' : 'it' ?> registers the buyer
        and their vehicle, so a return service visit needs no re-registration.
    </span>
    <?php if ($canConvert): ?>
    <form method="POST" class="d-inline"
          onsubmit="return confirm('Convert <?= $unconvertedDelivered ?> delivered lead(s) into clients?\n\nEach buyer is added to Clients and their linked vehicle registered to them.\nExisting customers are matched on phone/email rather than duplicated.\n\nNothing is deleted.')">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="convert_delivered">
        <button type="submit" class="acx-sbtn pri"><i class="fa fa-wand-magic-sparkles"></i>Convert to clients</button>
    </form>
    <?php else: ?>
    <span class="small text-muted">Ask a Super Admin to run the conversion.</span>
    <?php endif; ?>
</div>
<?php endif; ?>

<div class="acx-panel">
    <div class="acx-bar">
        <form method="get" class="acx-search" role="search">
            <?php if ($f !== 'all'): ?><input type="hidden" name="f" value="<?= e($f) ?>"><?php endif; ?>
            <?php if ($sort !== 'new'): ?><input type="hidden" name="sort" value="<?= e($sort) ?>"><?php endif; ?>
            <i class="fa fa-magnifying-glass"></i>
            <input type="search" name="q" value="<?= e($q) ?>" placeholder="Search name, phone, e-mail or ID…" aria-label="Search clients">
            <?php if ($q !== ''): ?><a href="<?= e($url(['q' => '', 'page' => 1])) ?>" class="clr" title="Clear the search"><i class="fa fa-xmark"></i></a><?php endif; ?>
        </form>
        <div class="acx-sort">
            <label for="acxSort"><i class="fa fa-arrow-down-wide-short"></i></label>
            <select id="acxSort" class="form-select form-select-sm" onchange="location.href=this.value">
                <?php foreach ($sorts as $key => $lbl): ?>
                <option value="<?= e($url(['sort' => $key, 'page' => 1])) ?>" <?= $key === $sort ? 'selected' : '' ?>><?= e($lbl) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <div class="acx-filters">
        <?php foreach ($filters as $key => [$lbl, $icon]): ?>
        <a href="<?= e($url(['f' => $key, 'page' => 1])) ?>" class="<?= $key === $f ? 'on' : '' ?> <?= $key === 'overdue' && $counts[$key] ? 'hot' : '' ?>">
            <i class="fa <?= $icon ?>"></i><?= e($lbl) ?><span class="n"><?= $k($counts[$key]) ?></span>
        </a>
        <?php endforeach; ?>
    </div>

    <?php if ($shown): ?>
    <div class="acx-clist">
        <div class="acx-crow head">
            <span></span><span>Client</span><span>Cars · visits</span><span>Last seen</span><span class="r">Spent with us</span><span class="r">Owed</span><span>Portal</span><span></span>
        </div>
        <?php foreach ($shown as $r):
            $seen = $lastSeen($r); $wa = $waDigits($r['phone']);
            $portal = ['active' => ['Active', 'emerald'], 'nopw' => ['No password', 'amber'], 'off' => ['Off', 'slate']][$r['portal']]; ?>
        <div class="acx-crow <?= $r['status'] !== 'active' ? 'dim' : '' ?>">
            <a class="av tier-<?= e($r['tier']) ?>" href="view.php?id=<?= (int)$r['id'] ?>" title="<?= e(caTier($r['business'])[0]) ?>"><?= e(cpInitials($r['name'])) ?></a>
            <div class="who">
                <a href="view.php?id=<?= (int)$r['id'] ?>" class="nm"><?= e($r['name']) ?></a>
                <span><?= e($r['phone'] ?: 'No phone') ?><?= $r['email'] ? ' · ' . e($r['email']) : '' ?></span>
            </div>
            <div class="ct"><span title="Cars"><i class="fa fa-car"></i><?= (int)$r['cars'] ?></span><span title="Service visits"><i class="fa fa-screwdriver-wrench"></i><?= (int)$r['bookings'] ?></span></div>
            <div class="sn"><?= $seen ? e(cpDate($seen)) : '<span class="mut">Not yet</span>' ?><small>since <?= e(cpDate($r['created_at'], 'M Y')) ?></small></div>
            <div class="mn r"><b><?= $r['spent'] > 0.5 ? $k($r['spent']) : '<span class="mut">—</span>' ?></b></div>
            <div class="mn r">
                <?php if ($r['owed'] > 0.5): ?><b class="due"><?= $k($r['owed']) ?></b><?php if ($r['overdue'] > 0.5): ?><small class="od"><?= $k($r['overdue']) ?> overdue</small><?php endif; ?>
                <?php elseif ($r['owed'] < -0.5): ?><b class="clear"><?= $k(-$r['owed']) ?></b><small>in credit</small>
                <?php else: ?><span class="mut">—</span><?php endif; ?>
            </div>
            <div class="pt"><span class="acx-chip t-<?= $portal[1] ?>"><i class="d"></i><?= $portal[0] ?></span></div>
            <div class="acts">
                <?php if (strlen($wa) >= 9): ?><a href="<?= canAccess('whatsapp') ? BASE_URL . '/modules/whatsapp/index.php?phone=' . urlencode($wa) : 'https://wa.me/' . e($wa) ?>" target="_blank" rel="noopener" class="acx-sbtn ico wa" title="WhatsApp"><i class="fab fa-whatsapp"></i></a><?php endif; ?>
                <a href="statement.php?id=<?= (int)$r['id'] ?>" target="_blank" class="acx-sbtn ico" title="Statement"><i class="fa fa-file-invoice"></i></a>
                <?php if (canWrite('clients')): ?><a href="edit.php?id=<?= (int)$r['id'] ?>" class="acx-sbtn ico" title="Edit"><i class="fa fa-pen"></i></a><?php endif; ?>
                <a href="view.php?id=<?= (int)$r['id'] ?>" class="acx-sbtn ico pri" title="Open the account"><i class="fa fa-arrow-right"></i></a>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php if ($pages > 1): ?>
    <nav class="acx-pager">
        <span><?= $k(($page - 1) * $per + 1) ?>–<?= $k(min($total, $page * $per)) ?> of <?= $k($total) ?></span>
        <div>
            <a class="acx-sbtn sm <?= $page <= 1 ? 'disabled' : '' ?>" href="<?= e($url(['page' => max(1, $page - 1)])) ?>"><i class="fa fa-chevron-left"></i></a>
            <?php for ($p = max(1, $page - 2); $p <= min($pages, $page + 2); $p++): ?>
            <a class="acx-sbtn sm <?= $p === $page ? 'pri' : '' ?>" href="<?= e($url(['page' => $p])) ?>"><?= $p ?></a>
            <?php endfor; ?>
            <a class="acx-sbtn sm <?= $page >= $pages ? 'disabled' : '' ?>" href="<?= e($url(['page' => min($pages, $page + 1)])) ?>"><i class="fa fa-chevron-right"></i></a>
        </div>
    </nav>
    <?php endif; ?>
    <?php else: ?>
    <div class="acx-empty"><div class="ic"><i class="fa fa-users"></i></div><b>No clients here</b>
        <p><?= $q !== '' ? 'Nobody matches “' . e($q) . '”.' : 'No client fits this filter.' ?></p>
        <a href="index.php" class="acx-sbtn">Show all clients</a></div>
    <?php endif; ?>
</div>

</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
