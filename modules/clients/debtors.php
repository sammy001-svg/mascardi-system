<?php
/**
 * Debtors & collections: every client who owes the company money, and how old
 * the money is.
 *
 * Each balance is aged by when it fell due: workshop invoices by their due
 * date, finance instalments by theirs, a car's balance by the deal's due date,
 * charges from delivery, older sales from the sale. Then grouped: not yet due,
 * 1–30, 31–60, 61–90 and over 90 days.
 *
 * From here the team can e-mail statements, or send a balance reminder on the
 * portal, e-mail, SMS and WhatsApp, to any number of clients at once; each is
 * recorded on the client's account. The list also comes as a spreadsheet.
 *
 * Figures from caRegister() (_register.php): the same rules as the account page.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_register.php';
require_once __DIR__ . '/../../includes/sms.php';
require_once __DIR__ . '/../../includes/whatsapp.php';
requireLogin();
canAccess('clients') || die('Access denied.');
$db      = getDB();
$me      = authUser();
$canSend = canWrite('clients');
$self    = BASE_URL . '/modules/clients/debtors.php';

// ── Send to the clients ticked ───────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array($_POST['bulk'] ?? '', ['reminder', 'statement'], true)) {
    $back = $self . (!empty($_POST['back']) && str_starts_with((string)$_POST['back'], '?') ? (string)$_POST['back'] : '');
    if (!$canSend) { setFlash('error', 'You do not have permission to send to clients.'); redirect($back); }
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($_POST['ids'] ?? [])))));
    if (!$ids) { setFlash('error', 'Tick at least one client first.'); redirect($back); }
    $capped = count($ids) > 100;
    $ids = array_slice($ids, 0, 100);
    @set_time_limit(900);
    $R = caRegister($db);
    $today = (string)cpVal($db, "SELECT CURDATE()", [], date('Y-m-d'));
    $sent = 0; $fail = []; $skipped = 0;
    $st = $db->prepare("SELECT * FROM clients WHERE id = ?");

    if ($_POST['bulk'] === 'reminder') {
        $channels = array_values(array_intersect((array)($_POST['channels'] ?? []), ['portal', 'email', 'sms', 'whatsapp']));
        if (!$channels) { setFlash('error', 'Pick at least one way to send the reminder.'); redirect($back); }
        foreach ($ids as $cid) {
            $st->execute([$cid]); $client = $st->fetch(PDO::FETCH_ASSOC);
            if (!$client || !isset($R[$cid]) || $R[$cid]['owed'] <= 0.5) { $skipped++; continue; }
            $res = caSendReminder($db, $client, $R[$cid], $channels, (string)($me['name'] ?? ''), 'reminder', (int)$me['id']);
            $okCh = array_keys(array_filter($res, static fn($x) => $x['ok']));
            if ($okCh) $sent++;
            else $fail[] = $client['name'] . ' (' . implode('; ', array_unique(array_map(static fn($x) => $x['error'] ?: 'failed', $res))) . ')';
        }
        $what = 'Balance reminder';
    } else {
        $period = $_POST['period'] ?? 'all';
        [$from, $to] = match ($period) {
            'year' => [substr($today, 0, 4) . '-01-01', $today],
            '12m'  => [date('Y-m-d', strtotime($today . ' -12 months +1 day')), $today],
            default => [null, null],
        };
        foreach ($ids as $cid) {
            $st->execute([$cid]); $client = $st->fetch(PDO::FETCH_ASSOC);
            if (!$client) { $skipped++; continue; }
            $res = caEmailStatement($db, $client, $from, $to, (int)$me['id']);
            if ($res['ok']) $sent++; else $fail[] = $client['name'] . ' (' . ($res['error'] ?: 'failed') . ')';
        }
        $what = 'Statement';
    }
    logActivity('notify', 'clients', null, $what . ' sent to ' . $sent . ' of ' . count($ids) . ' client(s) from Debtors'
                . ($fail ? '; not sent to ' . count($fail) : ''));
    $msg = $what . ($sent === 1 ? '' : 's') . ' sent to ' . $sent . ' client' . ($sent === 1 ? '' : 's') . '.';
    if ($fail)    $msg .= ' Not sent to ' . count($fail) . ': ' . implode(', ', array_slice($fail, 0, 6)) . (count($fail) > 6 ? ' and ' . (count($fail) - 6) . ' more' : '') . '.';
    if ($skipped) $msg .= ' ' . $skipped . ' skipped (no balance any more).';
    if ($capped)  $msg .= ' Only the first 100 were sent this time; send the rest in another round.';
    setFlash($fail ? ($sent ? 'warning' : 'error') : 'success', $msg);
    redirect($back);
}

// ── Who owes ─────────────────────────────────────────────────────────────────
$all     = caRegister($db);
$today   = (string)cpVal($db, "SELECT CURDATE()", [], date('Y-m-d'));
$buckets = caAgeBuckets();
$debtors = array_filter($all, static fn($r) => $r['owed'] > 0.5);

$bucketF = ['all' => 'All debtors', 'overdue' => 'Overdue', '60' => 'Over 30 days', '90' => 'Over 60 days', '91' => 'Over 90 days'];
$acctF   = ['all' => 'Every account', 'service' => 'Workshop', 'vehicle' => 'Car balances', 'charges' => 'Registration & charges', 'finance' => 'Finance plans'];
$b    = isset($bucketF[$_GET['bucket'] ?? '']) ? $_GET['bucket'] : 'all';
$acct = isset($acctF[$_GET['acct'] ?? '']) ? $_GET['acct'] : 'all';
$q    = trim((string)($_GET['q'] ?? ''));
$sorts = ['owed' => 'Owe the most', 'overdue' => 'Most overdue', 'oldest' => 'Oldest debt first', 'reminded' => 'Least recently reminded', 'name' => 'Name A–Z'];
$sort = isset($sorts[$_GET['sort'] ?? '']) ? $_GET['sort'] : 'owed';

$olderThan = static function (array $r, string $key): float {
    $sum = 0.0; $on = false;
    foreach ($r['age'] as $k => $v) { if ((string)$k === $key) $on = true; if ($on) $sum += $v; }
    return $sum;
};
$bucketCount = [];
foreach ($bucketF as $key => $_) {
    $bucketCount[$key] = count(array_filter($debtors, static fn($r) => $key === 'all' || ($key === 'overdue' ? $r['overdue'] > 0.5 : $olderThan($r, $key) > 0.5)));
}
$rows = array_filter($debtors, static function ($r) use ($b, $acct, $q, $olderThan) {
    if ($b === 'overdue' && $r['overdue'] <= 0.5) return false;
    if (!in_array($b, ['all', 'overdue'], true) && $olderThan($r, $b) <= 0.5) return false;
    if ($acct !== 'all' && $r['by_acct'][$acct] <= 0.5) return false;
    if ($q !== '') {
        $qn = mb_strtolower($q); $qd = preg_replace('/\D+/', '', $q);
        if (!str_contains(mb_strtolower($r['name']), $qn) && !str_contains(mb_strtolower($r['email']), $qn)
            && !(strlen($qd) >= 3 && str_contains(preg_replace('/\D+/', '', $r['phone']), ltrim($qd, '0')))) return false;
    }
    return true;
});
uasort($rows, match ($sort) {
    'overdue'  => static fn($x, $y) => $y['overdue'] <=> $x['overdue'] ?: $y['owed'] <=> $x['owed'],
    'oldest'   => static fn($x, $y) => strcmp((string)($x['oldest_due'] ?: '9999'), (string)($y['oldest_due'] ?: '9999')),
    'reminded' => static fn($x, $y) => strcmp((string)$x['last_reminder'], (string)$y['last_reminder']),
    'name'     => static fn($x, $y) => strcasecmp($x['name'], $y['name']),
    default    => static fn($x, $y) => $y['owed'] <=> $x['owed'],
});

// Totals over the clients shown.
$tot = ['owed' => 0.0, 'overdue' => 0.0] + array_fill_keys(array_keys($buckets), 0.0);
foreach ($rows as $r) { $tot['owed'] += $r['owed']; $tot['overdue'] += $r['overdue']; foreach ($r['age'] as $k => $v) $tot[$k] += $v; }
$byAcct = ['service' => 0.0, 'vehicle' => 0.0, 'charges' => 0.0, 'finance' => 0.0];
foreach ($debtors as $r) foreach ($r['by_acct'] as $k => $v) $byAcct[$k] += $v;
$allOwed = array_sum(array_column($debtors, 'owed'));
$allOver = array_sum(array_column($debtors, 'overdue'));
$all90   = array_sum(array_map(static fn($r) => $r['age']['91'], $debtors));
$ageAll  = array_fill_keys(array_keys($buckets), 0.0);
foreach ($debtors as $r) foreach ($r['age'] as $k => $v) $ageAll[$k] += $v;
$ageSum  = array_sum($ageAll) ?: 1;

// ── As a spreadsheet ─────────────────────────────────────────────────────────
if (($_GET['format'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="debtors-' . $today . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, array_merge(['Client no.', 'Name', 'Phone', 'E-mail', 'Owed'], array_values($buckets),
                              ['Workshop', 'Car balances', 'Registration & charges', 'Finance plans', 'Oldest overdue since', 'Last payment', 'Last reminded']));
    foreach ($rows as $r) {
        fputcsv($out, array_merge(['CL-' . str_pad((string)$r['id'], 5, '0', STR_PAD_LEFT), $r['name'], $r['phone'], $r['email'], round($r['owed'], 2)],
                                  array_map(static fn($v) => round($v, 2), array_values($r['age'])),
                                  [round($r['by_acct']['service'], 2), round($r['by_acct']['vehicle'], 2), round($r['by_acct']['charges'], 2), round($r['by_acct']['finance'], 2),
                                   $r['oldest_due'], $r['last_payment'], $r['last_reminder'] ? substr($r['last_reminder'], 0, 10) : '']));
    }
    fputcsv($out, array_merge(['', 'Total', '', '', round($tot['owed'], 2)], array_map(static fn($k) => round($tot[$k], 2), array_keys($buckets))));
    fclose($out);
    exit;
}

$k   = static fn($v) => number_format((float)$v);
$url = static function (array $set = []) use ($b, $acct, $q, $sort): string {
    $p = array_merge(['bucket' => $b, 'acct' => $acct, 'q' => $q, 'sort' => $sort], $set);
    $p = array_filter($p, static fn($v, $key) => $v !== '' && $v !== null && !($v === 'all' && in_array($key, ['bucket', 'acct'], true)) && !($key === 'sort' && $v === 'owed'), ARRAY_FILTER_USE_BOTH);
    return 'debtors.php' . ($p ? '?' . http_build_query($p) : '');
};
$back   = substr($url(), strlen('debtors.php'));
$tones  = ['0' => 'sky', '30' => 'amber', '60' => 'orange', '90' => 'rose', '91' => 'crimson'];
$chanOk = ['portal' => true, 'email' => getSetting('smtp_from_email', '') !== '', 'sms' => smsEnabled(), 'whatsapp' => whatsappEnabled()];
[$sampleSubj, $sampleMsg] = caReminderText(['name' => 'Jane Doe', 'owed' => 125000, 'overdue' => 40000], (string)($me['name'] ?? ''));

$pageTitle  = 'Debtors & collections';
$pageStyles = ['client_account.css'];
$extraJs = '<script src="' . BASE_URL . '/assets/js/client_debtors.js?v=' . (int)@filemtime(BASE_PATH . '/assets/js/client_debtors.js') . '"></script>';
include __DIR__ . '/../../includes/header.php';
?>
<div class="acx">

<section class="acx-hero sm">
    <div class="acx-hero-top">
        <div class="acx-who">
            <div class="acx-name">
                <h1>Debtors &amp; collections</h1>
                <div class="acx-tags">
                    <span class="acx-tag"><i class="fa fa-users"></i><?= $k(count($debtors)) ?> <?= count($debtors) === 1 ? 'client owes' : 'clients owe' ?> money</span>
                    <span class="acx-tag"><i class="fa fa-calendar-day"></i>As at <?= e(cpDate($today)) ?></span>
                </div>
            </div>
        </div>
        <div class="acx-acts">
            <a href="index.php" class="acx-btn"><i class="fa fa-users"></i>All clients</a>
            <a href="<?= e($url(['format' => 'csv'])) ?>" class="acx-btn icon" title="Download as a spreadsheet"><i class="fa fa-file-excel"></i></a>
        </div>
    </div>
    <div class="acx-figs">
        <div class="acx-fig owed <?= $allOwed > 0.5 ? 'has' : 'clear' ?>">
            <small><i class="fa fa-scale-balanced"></i>Owed to us</small>
            <b><span class="cur">KES</span><?= $k($allOwed) ?></b>
            <span>Every balance, due or not yet due</span>
        </div>
        <div class="acx-fig">
            <small><i class="fa fa-triangle-exclamation"></i>Overdue</small>
            <b><span class="cur">KES</span><?= $k($allOver) ?></b>
            <span><?= $k($bucketCount['overdue']) ?> client<?= $bucketCount['overdue'] === 1 ? '' : 's' ?> · <?= $allOwed > 0 ? round($allOver / $allOwed * 100) : 0 ?>% of what is owed</span>
        </div>
        <div class="acx-fig">
            <small><i class="fa fa-hourglass-end"></i>Over 90 days</small>
            <b><span class="cur">KES</span><?= $k($all90) ?></b>
            <span><?= $k($bucketCount['91']) ?> client<?= $bucketCount['91'] === 1 ? '' : 's' ?>: the hardest to collect</span>
        </div>
        <div class="acx-fig">
            <small><i class="fa fa-clock"></i>Not yet due</small>
            <b><span class="cur">KES</span><?= $k($ageAll['0']) ?></b>
            <span>Instalments, reservations and invoices still in time</span>
        </div>
    </div>
</section>

<div class="acx-grid acx-grid-even">
    <div class="acx-panel">
        <div class="acx-ph"><div><h3><span class="ic"><i class="fa fa-chart-bar"></i></span>How old the money is</h3><p>Every balance, by how long ago it fell due.</p></div></div>
        <div class="acx-pb">
            <div class="acx-aging">
                <?php foreach ($buckets as $key => $lbl): $pct = $ageAll[$key] / $ageSum * 100; if ($pct <= 0) continue; ?>
                <a href="<?= e($url(['bucket' => ['0' => 'all', '30' => 'overdue'][$key] ?? $key])) ?>" class="t-<?= $tones[$key] ?>" style="flex:<?= max(0.6, round($pct, 2)) ?>" title="<?= e($lbl) ?>: KES <?= $k($ageAll[$key]) ?>"><?= $pct >= 8 ? round($pct) . '%' : '' ?></a>
                <?php endforeach; ?>
            </div>
            <div class="acx-legend">
                <?php foreach ($buckets as $key => $lbl): ?>
                <div class="t-<?= $tones[$key] ?>"><i></i><span><?= e($lbl) ?></span><b>KES <?= $k($ageAll[$key]) ?></b></div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
    <div class="acx-panel">
        <div class="acx-ph"><div><h3><span class="ic"><i class="fa fa-layer-group"></i></span>By account</h3><p>Where the money is owed. Pick one to see who owes it.</p></div></div>
        <div class="acx-acctgrid">
            <?php foreach (['service' => ['Workshop', 'fa-screwdriver-wrench', 'sky'], 'vehicle' => ['Car balances', 'fa-key', 'violet'], 'charges' => ['Registration & charges', 'fa-id-card', 'teal'], 'finance' => ['Finance plans', 'fa-hand-holding-dollar', 'indigo']] as $key => [$lbl, $icon, $tone]): ?>
            <a href="<?= e($url(['acct' => $acct === $key ? 'all' : $key])) ?>" class="acx-acct t-<?= $tone ?> <?= $acct === $key ? 'on' : '' ?>">
                <span class="ic"><i class="fa <?= $icon ?>"></i></span>
                <span class="tx"><small><?= e($lbl) ?></small><b>KES <?= $k($byAcct[$key]) ?></b></span>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<form method="get" action="debtors.php" id="acxFind">
    <?php if ($b !== 'all'): ?><input type="hidden" name="bucket" value="<?= e($b) ?>"><?php endif; ?>
    <?php if ($acct !== 'all'): ?><input type="hidden" name="acct" value="<?= e($acct) ?>"><?php endif; ?>
    <?php if ($sort !== 'owed'): ?><input type="hidden" name="sort" value="<?= e($sort) ?>"><?php endif; ?>
</form>
<form method="POST" id="acxBulk">
<?= csrfField() ?>
<input type="hidden" name="back" value="<?= e($back) ?>">
<input type="hidden" name="bulk" value="" id="acxBulkAction">
<div class="acx-panel">
    <div class="acx-bar">
        <div class="acx-search" role="search">
            <i class="fa fa-magnifying-glass"></i>
            <input type="search" name="q" form="acxFind" value="<?= e($q) ?>" placeholder="Search name, phone or e-mail…" aria-label="Search debtors">
            <?php if ($q !== ''): ?><a href="<?= e($url(['q' => ''])) ?>" class="clr" title="Clear the search"><i class="fa fa-xmark"></i></a><?php endif; ?>
        </div>
        <div class="acx-sort">
            <label for="acxSort"><i class="fa fa-arrow-down-wide-short"></i></label>
            <select id="acxSort" class="form-select form-select-sm" onchange="location.href=this.value">
                <?php foreach ($sorts as $key => $lbl): ?>
                <option value="<?= e($url(['sort' => $key])) ?>" <?= $key === $sort ? 'selected' : '' ?>><?= e($lbl) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
    </div>
    <div class="acx-filters">
        <?php foreach ($bucketF as $key => $lbl): ?>
        <a href="<?= e($url(['bucket' => $key])) ?>" class="<?= $key === $b ? 'on' : '' ?> <?= $key === '91' && $bucketCount[$key] ? 'hot' : '' ?>"><?= e($lbl) ?><span class="n"><?= $k($bucketCount[$key]) ?></span></a>
        <?php endforeach; ?>
        <?php if ($acct !== 'all'): ?><a href="<?= e($url(['acct' => 'all'])) ?>" class="on"><i class="fa fa-xmark"></i><?= e($acctF[$acct]) ?></a><?php endif; ?>
    </div>

    <?php if ($rows): ?>
    <div class="acx-tw"><table class="acx-t acx-dt">
        <thead><tr>
            <?php if ($canSend): ?><th class="ck"><input type="checkbox" class="form-check-input" id="acxAll" aria-label="Select all"></th><?php endif; ?>
            <th>Client</th><th class="r">Owed</th>
            <?php foreach ($buckets as $key => $lbl): ?><th class="r ag t-<?= $tones[$key] ?>"><?= e($key === '0' ? 'Not due' : str_replace(' days', 'd', $lbl)) ?></th><?php endforeach; ?>
            <th>Overdue since</th><th>Last paid</th><th>Last reminded</th><th class="r"></th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $r): $days = $r['oldest_due'] ? (int)floor((strtotime($today) - strtotime($r['oldest_due'])) / 86400) : 0; ?>
        <tr>
            <?php if ($canSend): ?><td class="ck"><input type="checkbox" class="form-check-input acx-pick" name="ids[]" value="<?= (int)$r['id'] ?>" aria-label="Select <?= e($r['name']) ?>"></td><?php endif; ?>
            <td><a href="view.php?id=<?= (int)$r['id'] ?>" class="ref"><?= e($r['name']) ?></a><span class="sub"><?= e($r['phone'] ?: ($r['email'] ?: '—')) ?></span></td>
            <td class="r"><b class="due"><?= $k($r['owed']) ?></b></td>
            <?php foreach ($buckets as $key => $_): ?><td class="r ag <?= $r['age'][$key] > 0.5 ? 'has t-' . $tones[$key] : 'mut' ?>"><?= $r['age'][$key] > 0.5 ? $k($r['age'][$key]) : '—' ?></td><?php endforeach; ?>
            <td><?= $r['oldest_due'] ? e(cpDate($r['oldest_due'])) . '<span class="sub">' . $days . ' day' . ($days === 1 ? '' : 's') . '</span>' : '<span class="mut">Not overdue</span>' ?></td>
            <td><?= $r['last_payment'] ? e(cpDate($r['last_payment'])) : '<span class="mut">Never</span>' ?></td>
            <td><?= $r['last_reminder'] ? e(cpDate($r['last_reminder'])) : '<span class="mut">Never</span>' ?></td>
            <td class="r"><div class="acts">
                <a href="statement.php?id=<?= (int)$r['id'] ?>" target="_blank" class="acx-sbtn ico" title="Statement"><i class="fa fa-file-invoice"></i></a>
                <a href="view.php?id=<?= (int)$r['id'] ?>#messages" class="acx-sbtn ico" title="Write to them"><i class="fa fa-paper-plane"></i></a>
            </div></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr>
            <?php if ($canSend): ?><td></td><?php endif; ?>
            <td><?= $k(count($rows)) ?> client<?= count($rows) === 1 ? '' : 's' ?></td><td class="r"><?= $k($tot['owed']) ?></td>
            <?php foreach ($buckets as $key => $_): ?><td class="r"><?= $k($tot[$key]) ?></td><?php endforeach; ?>
            <td colspan="4"></td>
        </tr></tfoot>
    </table></div>
    <?php else: ?>
    <div class="acx-empty"><div class="ic"><i class="fa fa-face-smile"></i></div><b><?= $debtors ? 'Nobody here' : 'Nobody owes us anything' ?></b>
        <p><?= $debtors ? 'No debtor fits this filter.' : 'Every client account is settled.' ?></p>
        <?php if ($debtors): ?><a href="debtors.php" class="acx-sbtn">Show all debtors</a><?php endif; ?></div>
    <?php endif; ?>
</div>

<?php if ($canSend && $rows): ?>
<div class="acx-bulkbar" id="acxBulkBar" hidden>
    <span><b id="acxSel">0</b> selected</span>
    <button type="button" class="acx-sbtn pri" data-bs-toggle="modal" data-bs-target="#acxRemind"><i class="fa fa-bell"></i>Send a reminder</button>
    <button type="button" class="acx-sbtn" data-bs-toggle="modal" data-bs-target="#acxStmt"><i class="fa fa-file-invoice"></i>E-mail statements</button>
    <button type="button" class="acx-sbtn" id="acxClear"><i class="fa fa-xmark"></i>Clear</button>
</div>

<div class="modal fade" id="acxRemind" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-lg modal-dialog-centered"><div class="modal-content">
    <div class="modal-header"><h5 class="modal-title"><i class="fa fa-bell me-2 text-primary"></i>Send a balance reminder to <span class="acx-selcount">0</span> client(s)</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body acx-compose">
        <label class="fl">Send by</label>
        <div class="acx-chans">
            <?php foreach (cnChannelMeta() as $ch => [$lbl, $icon, $col]): $ok = $chanOk[$ch]; ?>
            <label class="acx-chan <?= $ok ? '' : 'off' ?>" style="--c:<?= e($col) ?>">
                <input type="checkbox" name="channels[]" value="<?= $ch ?>" <?= $ok && in_array($ch, ['portal', 'email'], true) ? 'checked' : '' ?> <?= $ok ? '' : 'disabled' ?>>
                <span class="bx"><span class="tp"><span class="ic"><i class="<?= str_starts_with($icon, 'fab') ? $icon : 'fa ' . $icon ?>"></i></span><span class="ck"><i class="fa fa-check"></i></span></span>
                    <b><?= e($lbl) ?></b><span><?= $ok ? ($ch === 'sms' ? 'Costs per message' : 'Where they have it') : ($ch === 'email' ? 'E-mail is not set up' : ($ch === 'sms' ? 'SMS is not set up' : 'Not connected')) ?></span></span>
            </label>
            <?php endforeach; ?>
        </div>
        <label class="fl">The message, worded for each client (example)</label>
        <div class="acx-sample"><b><?= e($sampleSubj) ?></b><pre><?= e($sampleMsg) ?></pre></div>
        <p class="small mt-2 mb-0" style="color:var(--text-3)"><i class="fa fa-circle-info me-1"></i>Each client gets their own balance and overdue amount. A channel a client cannot be reached on (no e-mail, no phone) is skipped and noted on their account. At most 100 clients per round.</p>
    </div>
    <div class="modal-footer"><button type="button" class="acx-sbtn" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="acx-sbtn pri" data-bulk="reminder"><i class="fa fa-paper-plane"></i>Send reminders</button></div>
</div></div></div>

<div class="modal fade" id="acxStmt" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered"><div class="modal-content">
    <div class="modal-header"><h5 class="modal-title"><i class="fa fa-file-invoice me-2 text-primary"></i>E-mail statements to <span class="acx-selcount">0</span> client(s)</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body acx-compose">
        <label class="fl" for="acxPeriod">Period</label>
        <select name="period" id="acxPeriod" class="form-select mb-3">
            <option value="all">All transactions</option>
            <option value="year">This year</option>
            <option value="12m">Last 12 months</option>
        </select>
        <?php if (!$chanOk['email']): ?><div class="acx-warn"><i class="fa fa-triangle-exclamation me-1"></i>E-mail is not set up (Settings › E-mail), so statements cannot be sent.</div><?php endif; ?>
        <p class="small mb-0" style="color:var(--text-3)"><i class="fa fa-circle-info me-1"></i>Each client receives their own statement on the letterhead, with a button to their portal. Clients without an e-mail address are skipped and listed afterwards.</p>
    </div>
    <div class="modal-footer"><button type="button" class="acx-sbtn" data-bs-dismiss="modal">Cancel</button>
        <button type="submit" class="acx-sbtn pri" data-bulk="statement" <?= $chanOk['email'] ? '' : 'disabled' ?>><i class="fa fa-envelope"></i>E-mail statements</button></div>
</div></div></div>
<?php endif; ?>
</form>

</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
