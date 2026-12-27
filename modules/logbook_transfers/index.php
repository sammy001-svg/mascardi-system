<?php
/**
 * Logbook transfers: every change of registered ownership the company is
 * seeing through at NTSA, and where each one has got to.
 *
 * Opens on the transfers still under way. The figures say what is waiting on
 * papers, what is with NTSA, and what is ready to hand over; a transfer open a
 * month or more is marked, because an unfinished transfer leaves a sold car in
 * the company's name.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_bootstrap.php';
requireLogin();
canAccess('logbook_transfers') || redirect(BASE_URL . '/index.php');

$db = getDB();
lbtEnsureSchema($db);
$canEdit  = canWrite('logbook_transfers');
$statuses = lbtStatuses();
$dirs     = lbtDirections();

$tabs = ['open' => 'Under way'] + array_map(static fn($s) => $s[0], $statuses) + ['all' => 'All'];
$tab  = array_key_exists((string)($_GET['tab'] ?? ''), $tabs) ? (string)$_GET['tab'] : 'open';
$q    = trim((string)($_GET['q'] ?? ''));
$dirF = array_key_exists((string)($_GET['dir'] ?? ''), $dirs) ? (string)$_GET['dir'] : '';

// ── The counts ───────────────────────────────────────────────────────────────
$byStatus = array_fill_keys(array_keys($statuses), 0);
$doneThisMonth = 0;
$late = 0;
try {
    foreach ($db->query("SELECT status, COUNT(*) n FROM logbook_transfers GROUP BY status")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $byStatus[(string)$r['status']] = (int)$r['n'];
    }
    $doneThisMonth = (int)$db->query("SELECT COUNT(*) FROM logbook_transfers
                                       WHERE status = 'handed_over'
                                         AND handed_over_on >= DATE_FORMAT(CURDATE(), '%Y-%m-01')")->fetchColumn();
    $late = (int)$db->query("SELECT COUNT(*) FROM logbook_transfers
                              WHERE status NOT IN ('handed_over','cancelled')
                                AND created_at < DATE_SUB(CURDATE(), INTERVAL 30 DAY)")->fetchColumn();
} catch (\Throwable $e) {
    error_log('logbook counts: ' . $e->getMessage());
}
$openN = array_sum($byStatus) - $byStatus['handed_over'] - $byStatus['cancelled'];
$tabN  = ['open' => $openN, 'all' => array_sum($byStatus)] + $byStatus;

// ── The rows ─────────────────────────────────────────────────────────────────
$where = []; $args = [];
if ($tab === 'open')      $where[] = "t.status NOT IN ('handed_over','cancelled')";
elseif ($tab !== 'all')   { $where[] = 't.status = ?'; $args[] = $tab; }
if ($dirF !== '')         { $where[] = 't.direction = ?'; $args[] = $dirF; }
if ($q !== '') {
    $where[] = '(t.transfer_number LIKE ? OR t.from_name LIKE ? OR t.to_name LIKE ? OR t.ntsa_reference LIKE ?
                OR c.registration_number LIKE ? OR c.chassis_number LIKE ? OR c.make LIKE ? OR c.model LIKE ?)';
    $like = '%' . $q . '%';
    array_push($args, $like, $like, $like, $like, $like, $like, $like, $like);
}
$rows = [];
try {
    $st = $db->prepare("SELECT t.*, c.make, c.model, c.year, c.registration_number, c.chassis_number,
                               DATEDIFF(CURDATE(), DATE(t.created_at)) AS age_days
                          FROM logbook_transfers t
                          LEFT JOIN cars c ON c.id = t.car_id
                         " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . "
                      ORDER BY FIELD(t.status, 'on_hold','pending','submitted','approved','collected','handed_over','cancelled'),
                               t.created_at ASC
                         LIMIT 500");
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $e) {
    error_log('logbook list: ' . $e->getMessage());
}

$link = static function (array $over) use ($tab, $q, $dirF): string {
    $p = array_merge(['tab' => $tab, 'q' => $q, 'dir' => $dirF], $over);
    $p = array_filter($p, static fn($v) => $v !== '' && $v !== null);
    if (($p['tab'] ?? '') === 'open') unset($p['tab']);
    return 'index.php' . ($p ? '?' . http_build_query($p) : '');
};

$pageTitle  = 'Logbook Transfers';
$pageStyles = ['leads.css', 'logbook.css'];
include __DIR__ . '/../../includes/header.php';
?>
<div class="ld">

<header class="ld-head">
    <div class="ld-title">
        <span class="ld-title-ico"><i class="fa fa-book" aria-hidden="true"></i></span>
        <div>
            <h1>Logbook transfers <span class="n"><?= number_format($openN) ?> under way</span></h1>
            <p>Every change of ownership at NTSA, from the papers to the new owner holding the logbook.</p>
        </div>
    </div>
    <div class="ld-actions">
        <?php if ($canEdit): ?>
        <a href="add.php" class="ld-btn primary"><i class="fa fa-plus"></i>New transfer</a>
        <?php endif; ?>
    </div>
</header>

<section class="ld-stats" aria-label="Summary">
    <a class="ld-stat t-wine" href="<?= e($link(['tab' => 'open'])) ?>">
        <span class="ic"><i class="fa fa-book-open"></i></span>
        <div><b><?= number_format($openN) ?></b><span>Under way<?= $late ? ' · ' . $late . ' over a month' : '' ?></span></div>
    </a>
    <a class="ld-stat t-gold" href="<?= e($link(['tab' => 'pending'])) ?>">
        <span class="ic"><i class="fa fa-folder-open"></i></span>
        <div><b><?= number_format($byStatus['pending']) ?></b><span>Collecting papers</span></div>
    </a>
    <a class="ld-stat t-sapphire" href="<?= e($link(['tab' => 'submitted'])) ?>">
        <span class="ic"><i class="fa fa-building-columns"></i></span>
        <div><b><?= number_format($byStatus['submitted'] + $byStatus['approved']) ?></b><span>With NTSA</span></div>
    </a>
    <a class="ld-stat t-coral" href="<?= e($link(['tab' => 'collected'])) ?>">
        <span class="ic"><i class="fa fa-handshake"></i></span>
        <div><b><?= number_format($byStatus['collected']) ?></b><span>Ready to hand over</span></div>
    </a>
    <a class="ld-stat t-emerald" href="<?= e($link(['tab' => 'handed_over'])) ?>">
        <span class="ic"><i class="fa fa-circle-check"></i></span>
        <div><b><?= number_format($doneThisMonth) ?></b><span>Handed over this month</span></div>
    </a>
</section>

<nav class="ld-tabs" aria-label="Status">
    <?php foreach ($tabs as $k => $lbl):
        $tone = $k === 'open' || $k === 'all' ? 'open' : ($statuses[$k][2] ?? 'open');
        if (!in_array($k, ['open', 'all', 'pending', 'submitted', 'approved', 'collected'], true) && empty($tabN[$k]) && $tab !== $k) continue;
    ?>
    <a class="ld-tab s-<?= e($tone) ?><?= $tab === $k ? ' on' : '' ?>" href="<?= e($link(['tab' => $k])) ?>" <?= $tab === $k ? 'aria-current="page"' : '' ?>>
        <span class="dot"></span><?= e($lbl) ?><b><?= number_format((int)($tabN[$k] ?? 0)) ?></b>
    </a>
    <?php endforeach; ?>
</nav>

<form method="GET" class="ld-bar" role="search">
    <?php if ($tab !== 'open'): ?><input type="hidden" name="tab" value="<?= e($tab) ?>"><?php endif; ?>
    <div class="ld-search">
        <i class="fa fa-magnifying-glass" aria-hidden="true"></i>
        <input type="search" name="q" class="form-control" value="<?= e($q) ?>" placeholder="Search reference, plate, chassis, owner, NTSA reference…" aria-label="Search transfers">
    </div>
    <select name="dir" class="form-select" aria-label="Direction" onchange="this.form.submit()">
        <option value="">Every direction</option>
        <?php foreach ($dirs as $k => [, $short]): ?>
        <option value="<?= e($k) ?>" <?= $dirF === $k ? 'selected' : '' ?>><?= e($short) ?></option>
        <?php endforeach; ?>
    </select>
    <button class="ld-btn primary"><i class="fa fa-magnifying-glass"></i>Search</button>
    <?php if ($q !== '' || $dirF !== ''): ?>
    <a href="<?= e($link(['q' => '', 'dir' => ''])) ?>" class="ld-btn"><i class="fa fa-rotate-left"></i>Clear</a>
    <?php endif; ?>
</form>

<section class="lb-card">
    <?php if (!$rows): ?>
    <div class="lb-empty">
        <div class="ic"><i class="fa fa-book"></i></div>
        <?php if ($q !== '' || $dirF !== ''): ?>
        <h3>No transfer matches</h3>
        <p>Try another search, or clear it to see them all.</p>
        <?php elseif ($tab === 'open'): ?>
        <h3>No transfers under way</h3>
        <p>When a car is sold, or bought in, open a transfer here and follow it to the new logbook.</p>
        <?php else: ?>
        <h3>Nothing here</h3>
        <p>No transfer is <?= e(strtolower($tabs[$tab])) ?>.</p>
        <?php endif; ?>
        <?php if ($canEdit): ?><a href="add.php" class="ld-btn primary d-inline-flex"><i class="fa fa-plus"></i>New transfer</a><?php endif; ?>
    </div>
    <?php else: ?>
    <div class="table-responsive">
        <table class="table table-hover lb-table">
            <thead>
                <tr>
                    <th class="ps-3">Ref</th>
                    <th>Car</th>
                    <th>From → to</th>
                    <th>Papers</th>
                    <th>Status</th>
                    <th>Opened</th>
                    <th class="pe-3"></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($rows as $r):
                [$sl, $si, $stone] = $statuses[$r['status']] ?? [ucfirst((string)$r['status']), 'fa-circle', 'cancelled'];
                [, $dShort, $dIcon] = $dirs[$r['direction']] ?? $dirs['to_buyer'];
                $docN  = lbtDocCount($r);
                $docT  = count(lbtDocs());
                $open  = lbtIsOpen((string)$r['status']);
                $age   = (int)$r['age_days'];
                $plate = trim((string)$r['registration_number']) !== '' ? strtoupper((string)$r['registration_number']) : '';
            ?>
                <tr>
                    <td class="ps-3">
                        <a class="lb-ref" href="view.php?id=<?= (int)$r['id'] ?>"><?= e($r['transfer_number']) ?></a>
                        <div class="lb-dir mt-1"><i class="fa <?= e($dIcon) ?>"></i><?= e($dShort) ?></div>
                    </td>
                    <td class="lb-car">
                        <b><?= e(lbtCarLabel($r, false) ?: 'Car #' . (int)$r['car_id']) ?></b>
                        <?php if ($plate !== ''): ?><span class="lb-plate"><?= e($plate) ?></span>
                        <?php elseif ($r['chassis_number']): ?><span class="lb-chassis"><?= e((string)$r['chassis_number']) ?></span><?php endif; ?>
                    </td>
                    <td>
                        <div class="lb-who">
                            <span><b title="<?= e($r['from_name']) ?>"><?= e($r['from_name']) ?></b><small>now</small></span>
                            <i class="fa fa-arrow-right"></i>
                            <span><b title="<?= e($r['to_name']) ?>"><?= e($r['to_name']) ?></b><small>new owner</small></span>
                        </div>
                    </td>
                    <td>
                        <span class="lb-docs-mini" title="<?= $docN ?> of <?= $docT ?> papers in hand">
                            <span class="bar"><i style="width:<?= round($docN / $docT * 100) ?>%"></i></span><?= $docN ?>/<?= $docT ?>
                        </span>
                    </td>
                    <td>
                        <span class="ld-chip s-<?= e($stone) ?>"><i class="fa <?= e($si) ?>"></i><?= e($sl) ?></span>
                        <?php if ($r['ntsa_reference']): ?><div class="lb-chassis mt-1"><?= e((string)$r['ntsa_reference']) ?></div><?php endif; ?>
                    </td>
                    <td>
                        <span class="lb-age<?= $open && $age > 30 ? ' late' : '' ?>" title="Opened <?= e(fmtDate($r['created_at'], 'j M Y')) ?>">
                            <?= e(fmtDate($r['created_at'], 'j M Y')) ?>
                            <?php if ($open): ?><br><?= $age === 0 ? 'today' : $age . ' day' . ($age === 1 ? '' : 's') ?><?php endif; ?>
                        </span>
                    </td>
                    <td class="pe-3 text-end">
                        <a href="view.php?id=<?= (int)$r['id'] ?>" class="btn btn-sm btn-outline-primary">Open</a>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</section>

</div><!-- /.ld -->
<?php include __DIR__ . '/../../includes/footer.php'; ?>
