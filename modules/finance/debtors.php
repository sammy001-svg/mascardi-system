<?php
/**
 * Debtors & collections: everybody who owes on the Receivables book, and how
 * old the money is.
 *
 * Read from the Receivables book itself (creditBook(), _credit.php), so every
 * figure here is a figure on the Receivables page: the same accounts, the same
 * balances, the unpaid instalments aged by their due dates into the same groups
 * as the book's banner (not yet due, 1–30, 31–60, 61–90, over 90 days).
 *
 * One line per debtor: a buyer with two cars on credit is one line, with both
 * accounts under their name. Worst first by default: the longest overdue, then
 * the most overdue.
 *
 * The finance team can tick debtors and send each of their accounts a reminder:
 * the same reminder as the account's own Remind button (creditEmailReminder(),
 * stage 'manual'), by e-mail and on the channels switched on in Reminder
 * Settings, and logged on the account. The list also comes as a spreadsheet.
 *
 * This page used to live in the Customer Relations portal (Clients › Debtors &
 * collections), reading every client's account; it belongs with the book.
 */

require_once __DIR__ . '/_credit.php';
require_once __DIR__ . '/_shell.php';
require_once __DIR__ . '/_figures.php';
requireLogin();

if (!creditCanView()) {
    setFlash('danger', 'You do not have access to the receivables book.');
    redirect(BASE_URL . '/index.php');
}
finEnterWorkspace();

$db   = getDB();
creditMigrate($db);
$self = BASE_URL . '/modules/finance/debtors.php';

/** Which debtor an account belongs to: the same name and phone, else the client, else itself. */
function dbKey(array $r): string
{
    $name  = mb_strtolower(trim((string)preg_replace('/\s+/', ' ', (string)($r['buyer'] ?? ''))));
    $phone = substr((string)preg_replace('/\D/', '', (string)($r['phone'] ?? '')), -9);
    if ($phone !== '') return 'p' . substr(md5($name . '|' . $phone), 0, 16);
    if ((int)($r['client_id'] ?? 0) > 0) return 'c' . (int)$r['client_id'];
    return 'a' . (int)$r['id'];
}

/** The age groups, oldest last, as the Receivables banner names them. */
function dbAges(): array
{
    return ['0' => 'Not yet due', '30' => '1–30 days', '60' => '31–60 days', '90' => '61–90 days', '91' => 'Over 90 days'];
}

/**
 * Everybody who owes on the book, one entry each, with what they owe in each
 * age group. Two queries however many accounts: the book, and the ages.
 */
function dbDebtors(PDO $db): array
{
    $book = array_values(array_filter(creditBook($db, ['running_only' => false]),
        static fn($r) => ($r['standing']['key'] ?? '') !== 'cleared' && (float)$r['balance'] > 0.009));
    if (!$book) return [];

    $ids = array_map(static fn($r) => (int)$r['id'], $book);
    $in  = implode(',', array_fill(0, count($ids), '?'));
    $age = [];
    foreach (finRowsSafe($db, "SELECT agreement_id,
                                      CASE WHEN due_date >= CURDATE() THEN 'b0'
                                           WHEN DATEDIFF(CURDATE(), due_date) <= 30 THEN 'b30'
                                           WHEN DATEDIFF(CURDATE(), due_date) <= 60 THEN 'b60'
                                           WHEN DATEDIFF(CURDATE(), due_date) <= 90 THEN 'b90' ELSE 'b91' END AS b,
                                      SUM(amount - amount_paid) AS t
                                 FROM credit_installments
                                WHERE agreement_id IN ($in) AND amount - amount_paid > 0.009
                             GROUP BY agreement_id, b", $ids) as $a) {
        $age[(int)$a['agreement_id']][substr((string)$a['b'], 1)] = (float)$a['t'];
    }

    $out = [];
    foreach ($book as $r) {
        $k = dbKey($r);
        if (!isset($out[$k])) {
            $out[$k] = ['key' => $k, 'name' => trim((string)($r['buyer'] ?? '')) ?: 'Unnamed buyer',
                        'phone' => (string)($r['phone'] ?? ''), 'email' => (string)($r['email'] ?? ''),
                        'accounts' => [], 'managers' => [], 'age' => array_fill_keys(array_keys(dbAges()), 0.0),
                        'balance' => 0.0, 'overdue' => 0.0, 'days' => 0, 'last_paid' => '', 'legal' => false, 'find' => ''];
        }
        $d = &$out[$k];
        $d['accounts'][] = $r;
        if ((int)($r['account_manager_id'] ?? 0) > 0) $d['managers'][(int)$r['account_manager_id']] = (string)($r['manager_name'] ?? '');
        foreach ($age[(int)$r['id']] ?? [] as $b => $v) $d['age'][$b] += $v;
        $d['balance'] += (float)$r['balance'];
        $d['overdue'] += (float)$r['overdue_amount'];
        $d['days']     = max($d['days'], (int)$r['days_over']);
        if ((string)$r['last_paid_on'] > $d['last_paid']) $d['last_paid'] = (string)$r['last_paid_on'];
        if (($r['standing']['key'] ?? '') === 'legal') $d['legal'] = true;
        if ($d['phone'] === '' && !empty($r['phone'])) $d['phone'] = (string)$r['phone'];
        if ($d['email'] === '' && !empty($r['email'])) $d['email'] = (string)$r['email'];
        $d['find'] .= ' ' . mb_strtolower(implode(' ', [$r['buyer'] ?? '', $r['phone'] ?? '', $r['registration_number'] ?? '',
                                                         $r['reference'] ?? '', $r['car'] ?? '', $r['manager_name'] ?? '']));
        unset($d);
    }
    foreach ($out as &$d) {
        $d['worst'] = '0';
        foreach (['91', '90', '60', '30'] as $b) if ($d['age'][$b] > 0.5) { $d['worst'] = $b; break; }
    }
    unset($d);
    return array_values($out);
}

$debtors = dbDebtors($db);

// ── Send the ticked debtors a reminder ───────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['bulk'] ?? '') === 'reminder') {
    verifyCsrf();
    $back = $self . (str_starts_with((string)($_POST['back'] ?? ''), '?') ? (string)$_POST['back'] : '');
    if (!creditCanRecord()) { setFlash('danger', 'You do not have permission to send reminders.'); redirect($back); }
    $keys = array_values(array_unique(array_filter(array_map('strval', (array)($_POST['ids'] ?? [])))));
    if (!$keys) { setFlash('warning', 'Tick at least one debtor first.'); redirect($back); }

    @set_time_limit(900);
    $byKey = [];
    foreach ($debtors as $d) $byKey[$d['key']] = $d;
    $accounts = [];
    foreach ($keys as $k) foreach ($byKey[$k]['accounts'] ?? [] as $a) $accounts[(int)$a['id']] = $a;
    $capped   = count($accounts) > 100;
    $accounts = array_slice($accounts, 0, 100, true);

    // The earliest unpaid instalment on each account: what the Remind button reminds about.
    $next = $db->prepare("SELECT ci.*, DATEDIFF(ci.due_date, CURDATE()) AS days_until,
                                 GREATEST(DATEDIFF(CURDATE(), ci.due_date), 0) AS days_over
                            FROM credit_installments ci
                           WHERE ci.agreement_id = ? AND ci.amount_paid < ci.amount
                        ORDER BY ci.seq LIMIT 1");
    $emailed = 0; $noEmail = 0; $nothing = 0; $failed = [];
    foreach ($accounts as $aid => $a) {
        $next->execute([$aid]);
        $inst = $next->fetch(PDO::FETCH_ASSOC);
        if (!$inst) { $nothing++; continue; }
        $r = creditEmailReminder($db, $inst, 'manual');
        if (!empty($r['sent'])) $emailed++;
        elseif (str_contains(strtolower((string)$r['note']), 'no email')) $noEmail++;
        else $failed[] = (trim((string)($a['buyer'] ?? '')) ?: 'Account ' . $aid) . ': ' . $r['note'];
    }
    $sentN = count($accounts) - $nothing;
    logActivity('notify', 'credit_agreements', null,
        'Balance reminder sent from Debtors & collections for ' . $sentN . ' account(s): ' . $emailed . ' by e-mail, '
        . $noEmail . ' with no e-mail address' . ($failed ? ', ' . count($failed) . ' e-mail(s) failed' : ''));

    $msg = 'Reminder sent for ' . $sentN . ' account' . ($sentN === 1 ? '' : 's') . ': ' . $emailed . ' by e-mail.';
    if ($noEmail) $msg .= ' ' . $noEmail . ' ha' . ($noEmail === 1 ? 's' : 've') . ' no e-mail address, so they get it only on the portal, SMS or WhatsApp, where those are switched on in Reminder Settings.';
    if ($failed)  $msg .= ' Could not e-mail: ' . implode('; ', array_slice($failed, 0, 5)) . (count($failed) > 5 ? '; and ' . (count($failed) - 5) . ' more.' : '.');
    if ($capped)  $msg .= ' Only the first 100 accounts were sent this time; send again for the rest.';
    setFlash($failed ? 'warning' : 'success', $msg);
    redirect($back);
}

// ── What is asked for ────────────────────────────────────────────────────────
$filters = ['' => 'Everyone', 'overdue' => 'Overdue', '30' => 'Over 30 days', '60' => 'Over 60 days', '90' => 'Over 90 days', 'current' => 'Not yet due'];
$sorts   = ['oldest' => 'Longest overdue', 'overdue' => 'Most overdue', 'owed' => 'Owe the most', 'name' => 'Name A–Z'];
$fAge    = isset($filters[$_GET['age'] ?? '']) ? (string)$_GET['age'] : '';
$fSort   = isset($sorts[$_GET['sort'] ?? '']) ? (string)$_GET['sort'] : 'oldest';
$fQ      = trim((string)($_GET['q'] ?? ''));
$fMgr    = (int)($_GET['manager'] ?? 0);

$inAge = static function (array $d, string $f): bool {
    $a = $d['age'];
    return match ($f) {
        'overdue' => $d['overdue'] > 0.5,
        '30'      => $a['60'] + $a['90'] + $a['91'] > 0.5,
        '60'      => $a['90'] + $a['91'] > 0.5,
        '90'      => $a['91'] > 0.5,
        'current' => $d['overdue'] <= 0.5,
        default   => true,
    };
};
$counts = [];
foreach (array_keys($filters) as $k) $counts[$k] = count(array_filter($debtors, static fn($d) => $inAge($d, $k)));

$list = array_values(array_filter($debtors, static function (array $d) use ($inAge, $fAge, $fQ, $fMgr): bool {
    if (!$inAge($d, $fAge)) return false;
    if ($fMgr && !isset($d['managers'][$fMgr])) return false;
    if ($fQ !== '' && !str_contains($d['find'], mb_strtolower($fQ))) return false;
    return true;
}));
usort($list, match ($fSort) {
    'overdue' => static fn($a, $b) => [$b['overdue'], $b['balance']] <=> [$a['overdue'], $a['balance']],
    'owed'    => static fn($a, $b) => $b['balance'] <=> $a['balance'],
    'name'    => static fn($a, $b) => strcasecmp($a['name'], $b['name']),
    default   => static fn($a, $b) => [$b['days'], $b['overdue'], $b['balance']] <=> [$a['days'], $a['overdue'], $a['balance']],
});

$managers = [];
foreach ($debtors as $d) foreach ($d['managers'] as $mid => $mn) if ($mn !== '') $managers[$mid] = $mn;
asort($managers);

$url = static function (array $over = []) use ($fAge, $fSort, $fQ, $fMgr): string {
    $p = array_merge(['age' => $fAge, 'sort' => $fSort === 'oldest' ? '' : $fSort, 'q' => $fQ, 'manager' => $fMgr ?: ''], $over);
    $p = array_filter($p, static fn($v) => $v !== '' && $v !== null);
    return '?' . http_build_query($p);
};

// ── The list as a spreadsheet ────────────────────────────────────────────────
if (($_GET['format'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="debtors-' . date('Y-m-d') . ($fAge !== '' ? '-' . $fAge : '') . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Debtor', 'Phone', 'E-mail', 'Accounts', 'Vehicles', 'Account manager', 'Not yet due', '1-30 days', '31-60 days',
                   '61-90 days', 'Over 90 days', 'Overdue', 'Outstanding', 'Days late', 'Last paid', 'With lawyers']);
    foreach ($list as $d) {
        fputcsv($out, [$d['name'], $d['phone'], $d['email'],
                       implode(', ', array_filter(array_map(static fn($a) => (string)($a['reference'] ?? ''), $d['accounts']))),
                       implode(', ', array_filter(array_map(static fn($a) => trim(($a['car'] ?? '') . ' ' . ($a['registration_number'] ?? '')), $d['accounts']))),
                       implode(', ', array_unique(array_filter($d['managers']))),
                       round($d['age']['0'], 2), round($d['age']['30'], 2), round($d['age']['60'], 2), round($d['age']['90'], 2), round($d['age']['91'], 2),
                       round($d['overdue'], 2), round($d['balance'], 2), $d['days'], $d['last_paid'], $d['legal'] ? 'Yes' : '']);
    }
    fclose($out);
    exit;
}

// ── The banner's figures, over everybody ─────────────────────────────────────
$tot = ['balance' => 0.0, 'overdue' => 0.0, 'accounts' => 0, 'over_n' => 0, 'legal' => 0.0, 'legal_n' => 0,
        'age' => array_fill_keys(array_keys(dbAges()), 0.0), 'age_n' => array_fill_keys(array_keys(dbAges()), 0)];
foreach ($debtors as $d) {
    $tot['balance']  += $d['balance'];
    $tot['overdue']  += $d['overdue'];
    $tot['accounts'] += count($d['accounts']);
    if ($d['overdue'] > 0.5) $tot['over_n']++;
    if ($d['legal']) { $tot['legal'] += $d['balance']; $tot['legal_n']++; }
    foreach ($d['age'] as $b => $v) { $tot['age'][$b] += $v; if ($v > 0.5) $tot['age_n'][$b]++; }
}
$over60   = $tot['age']['90'] + $tot['age']['91'];
$over60n  = count(array_filter($debtors, static fn($d) => $d['age']['90'] + $d['age']['91'] > 0.5));
$ageTotal = array_sum($tot['age']) ?: 1;
$now      = (string)$db->query("SELECT DATE_FORMAT(NOW(), '%e %b %Y, %H:%i')")->fetchColumn();
$canSend  = creditCanRecord();

$pageTitle = 'Debtors & collections';
if ($canSend) {
    $extraJs = <<<'JS'
<script>
(function () {
    var form = document.getElementById('dbBulk');
    if (!form) return;
    var all   = document.getElementById('dbAll');
    var picks = Array.prototype.slice.call(form.querySelectorAll('.db-pick'));
    var bar   = document.getElementById('dbBar');
    function count() { return picks.filter(function (p) { return p.checked; }).length; }
    function refresh() {
        var n = count();
        bar.hidden = n === 0;
        document.getElementById('dbSel').textContent = n;
        if (all) { all.checked = n > 0 && n === picks.length; all.indeterminate = n > 0 && n < picks.length; }
        picks.forEach(function (p) { p.closest('tr').classList.toggle('picked', p.checked); });
    }
    if (all) all.addEventListener('change', function () { picks.forEach(function (p) { p.checked = all.checked; }); refresh(); });
    picks.forEach(function (p) { p.addEventListener('change', refresh); });
    document.getElementById('dbClear').addEventListener('click', function () { picks.forEach(function (p) { p.checked = false; }); refresh(); });
    form.addEventListener('submit', function (ev) {
        var n = count();
        if (!n) { ev.preventDefault(); return; }
        if (!confirm('Send a balance reminder to the ' + n + ' debtor' + (n === 1 ? '' : 's') + ' ticked, for each of their accounts?')) { ev.preventDefault(); return; }
        var b = document.getElementById('dbSend');
        b.disabled = true; b.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Sending…';
    });
    refresh();
}());
</script>
JS;
}

include __DIR__ . '/../../includes/header.php';
?>
<?php include __DIR__ . '/_style.php'; ?>

<link href="<?= BASE_URL ?>/assets/css/receivables.css?v=<?= (int) @filemtime(BASE_PATH . '/assets/css/receivables.css') ?>" rel="stylesheet">

<div class="fin rv db">

    <section class="rv-hero">
        <div class="rv-top">
            <div>
                <div class="rv-kick"><i class="fa fa-scale-balanced"></i>Receivables · Debtors &amp; collections</div>
                <div class="rv-big"><small>KES</small><span class="tnum"><?= e(number_format($tot['balance'])) ?></span></div>
                <div class="rv-sub">Owed by <?= count($debtors) ?> debtor<?= count($debtors) === 1 ? '' : 's' ?> on <?= (int)$tot['accounts'] ?> account<?= $tot['accounts'] === 1 ? '' : 's' ?> · as at <?= e($now) ?></div>
            </div>
            <div class="rv-acts">
                <a class="rv-btn pri" href="<?= BASE_URL ?>/modules/finance/receivables.php"><i class="fa fa-hand-holding-dollar"></i>Receivables</a>
                <a class="rv-btn" href="<?= BASE_URL ?>/modules/finance/month.php"><i class="fa fa-calendar-check"></i>Monthly collection</a>
                <?php if (hasRole('finance_manager')): ?><a class="rv-btn" href="<?= BASE_URL ?>/modules/finance/settings.php" title="Reminders and notifications"><i class="fa fa-bell"></i></a><?php endif; ?>
            </div>
        </div>
        <div class="rv-kpis">
            <div class="rv-kpi <?= $tot['overdue'] > 0.5 ? 'bad' : 'good' ?>">
                <small><i class="fa fa-triangle-exclamation"></i>Overdue</small>
                <b>KES <?= e(finShort($tot['overdue'])) ?></b>
                <span><?= (int)$tot['over_n'] ?> debtor<?= $tot['over_n'] === 1 ? '' : 's' ?></span>
            </div>
            <div class="rv-kpi">
                <small><i class="fa fa-clock"></i>Not yet due</small>
                <b>KES <?= e(finShort($tot['age']['0'])) ?></b>
                <span>still to fall due</span>
            </div>
            <div class="rv-kpi <?= $over60 > 0.5 ? 'bad' : '' ?>">
                <small><i class="fa fa-hourglass-half"></i>Over 60 days</small>
                <b>KES <?= e(finShort($over60)) ?></b>
                <span><?= $over60n ?> debtor<?= $over60n === 1 ? '' : 's' ?></span>
            </div>
            <div class="rv-kpi <?= $tot['age']['91'] > 0.5 ? 'bad' : '' ?>">
                <small><i class="fa fa-calendar-xmark"></i>Over 90 days</small>
                <b>KES <?= e(finShort($tot['age']['91'])) ?></b>
                <span><?= (int)$tot['age_n']['91'] ?> debtor<?= $tot['age_n']['91'] === 1 ? '' : 's' ?></span>
            </div>
            <div class="rv-kpi">
                <small><i class="fa fa-gavel"></i>With lawyers</small>
                <b>KES <?= e(finShort($tot['legal'])) ?></b>
                <span><?= (int)$tot['legal_n'] ?> debtor<?= $tot['legal_n'] === 1 ? '' : 's' ?></span>
            </div>
        </div>
        <?php if (array_sum($tot['age']) > 0.5): ?>
        <div class="rv-age">
            <div class="rv-age-h"><span>How old the money is</span><span>KES <?= e(finShort(array_sum($tot['age']))) ?> unpaid</span></div>
            <div class="rv-bar" role="img" aria-label="Unpaid instalments by age">
                <?php foreach ($tot['age'] as $b => $v): if ($v <= 0.5) continue; ?>
                <i class="ag<?= $b ?>" style="flex:<?= max(0.8, round($v / $ageTotal * 100, 2)) ?>" title="<?= e(dbAges()[$b]) ?>: KES <?= e(number_format($v)) ?>"></i>
                <?php endforeach; ?>
            </div>
            <div class="rv-legend">
                <?php foreach (dbAges() as $b => $lbl): ?>
                <span><i class="ag<?= $b ?>"></i><?= e($lbl) ?> <b>KES <?= e(finShort($tot['age'][$b])) ?></b></span>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </section>

    <?php if (!$debtors): ?>
    <div class="fin-note"><i class="fa fa-circle-check" style="color:var(--fin-good)"></i><div>Nobody owes anything on the Receivables book.</div></div>
    <?php else: ?>

    <div class="rv-tools">
        <div class="rv-chips">
            <?php foreach ($filters as $k => $lbl): ?>
            <a class="rv-chip<?= $fAge === $k ? ' on' : '' ?><?= in_array($k, ['60', '90'], true) && $counts[$k] ? ' hot' : '' ?>" href="<?= e($url(['age' => $k])) ?>">
                <?= e($lbl) ?> <span class="n"><?= (int)$counts[$k] ?></span>
            </a>
            <?php endforeach; ?>
        </div>
        <form class="rv-find" method="get">
            <?php if ($fAge !== ''): ?><input type="hidden" name="age" value="<?= e($fAge) ?>"><?php endif; ?>
            <div class="rv-search"><i class="fa fa-magnifying-glass"></i>
                <input type="search" name="q" class="form-control" value="<?= e($fQ) ?>" placeholder="Name, phone, registration, reference"></div>
            <?php if ($managers): ?>
            <select name="manager" class="form-select" onchange="this.form.submit()" aria-label="Account manager">
                <option value="">Every account manager</option>
                <?php foreach ($managers as $mid => $mn): ?><option value="<?= (int)$mid ?>" <?= $fMgr === (int)$mid ? 'selected' : '' ?>><?= e($mn) ?></option><?php endforeach; ?>
            </select>
            <?php endif; ?>
            <select name="sort" class="form-select" onchange="this.form.submit()" aria-label="Order">
                <?php foreach ($sorts as $k => $lbl): ?><option value="<?= e($k) ?>" <?= $fSort === $k ? 'selected' : '' ?>><?= e($lbl) ?></option><?php endforeach; ?>
            </select>
            <a class="rv-ico-btn" href="<?= e($url(['format' => 'csv'])) ?>" title="Download this list as a spreadsheet"><i class="fa fa-file-excel"></i></a>
        </form>
    </div>

    <?php if (!$list): ?>
    <div class="fin-note"><i class="fa fa-filter-circle-xmark"></i><div>Nobody matches. <a href="<?= e($self) ?>">Show everyone</a>.</div></div>
    <?php else: ?>
    <form method="post" id="dbBulk">
        <?= csrfField() ?>
        <input type="hidden" name="bulk" value="reminder">
        <input type="hidden" name="back" value="<?= e($url()) ?>">
        <?php if ($canSend): ?>
        <div class="db-bar" id="dbBar" hidden>
            <span><b id="dbSel">0</b> ticked</span>
            <button type="submit" class="db-bar-go" id="dbSend"><i class="fa fa-paper-plane"></i> Send reminder</button>
            <button type="button" class="db-bar-x" id="dbClear">Clear</button>
            <span class="db-bar-note">The same reminder as each account's Remind button: by e-mail, and on the portal, SMS and WhatsApp as set in Reminder Settings.</span>
        </div>
        <?php endif; ?>
        <div class="db-wrap">
            <table class="db-table">
                <thead>
                    <tr>
                        <?php if ($canSend): ?><th class="db-c"><input type="checkbox" class="db-pick-all" id="dbAll" aria-label="Tick everyone shown"></th><?php endif; ?>
                        <th>Debtor</th>
                        <th>Account manager</th>
                        <?php foreach (dbAges() as $b => $lbl): ?><th class="n"><?= e($lbl) ?></th><?php endforeach; ?>
                        <th class="n">Outstanding</th>
                        <th>Last paid</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                <?php $sum = ['balance' => 0.0, 'age' => array_fill_keys(array_keys(dbAges()), 0.0)];
                foreach ($list as $d):
                    $sum['balance'] += $d['balance'];
                    foreach ($d['age'] as $b => $v) $sum['age'][$b] += $v;
                    $digits = preg_replace('/\D/', '', $d['phone']);
                    $wa     = $digits !== '' ? (str_starts_with($digits, '0') ? '254' . substr($digits, 1) : $digits) : '';
                    $tone   = $d['legal'] ? 'legal' : $d['worst'];
                ?>
                    <tr class="t-<?= e($tone) ?>">
                        <?php if ($canSend): ?><td class="db-c"><input type="checkbox" class="db-pick" name="ids[]" value="<?= e($d['key']) ?>" aria-label="Tick <?= e($d['name']) ?>"></td><?php endif; ?>
                        <td class="db-who">
                            <b><?= e($d['name']) ?><?php if ($d['legal']): ?> <span class="rv-pill legal"><i class="fa fa-gavel"></i>With lawyers</span><?php endif; ?></b>
                            <span><?= e($d['phone'] ?: 'No phone on file') ?><?php if ($d['days'] > 0): ?> · <span class="db-late"><?= (int)$d['days'] ?> days late</span><?php endif; ?></span>
                            <div class="db-accts">
                                <?php foreach ($d['accounts'] as $a): ?>
                                <a href="<?= BASE_URL ?>/modules/finance/account.php?id=<?= (int)$a['id'] ?>">
                                    <i class="fa fa-file-invoice-dollar"></i><?= e(trim(implode(' · ', array_filter([(string)($a['reference'] ?? ''), (string)($a['car'] ?? ''), (string)($a['registration_number'] ?? '')]))) ?: 'Account #' . (int)$a['id']) ?>
                                </a>
                                <?php endforeach; ?>
                            </div>
                        </td>
                        <td class="db-mgr"><?= e(implode(', ', array_unique(array_filter($d['managers']))) ?: '—') ?></td>
                        <?php foreach ($d['age'] as $b => $v): ?>
                        <td class="n<?= $v <= 0.5 ? ' zero' : ($b === '91' ? ' db-late' : '') ?>"><?= $v > 0.5 ? e(number_format($v)) : '—' ?></td>
                        <?php endforeach; ?>
                        <td class="n db-owed"><?= e(number_format($d['balance'])) ?></td>
                        <td class="db-paid"><?= $d['last_paid'] !== '' ? e(fmtDate($d['last_paid'], 'j M Y')) : '<span class="zero">Never</span>' ?></td>
                        <td class="db-do rv-do">
                            <?php if ($wa !== ''): ?><a class="wa" href="https://wa.me/<?= e($wa) ?>" target="_blank" rel="noopener" title="WhatsApp <?= e($d['name']) ?>"><i class="fa-brands fa-whatsapp"></i></a>
                            <a href="tel:<?= e($d['phone']) ?>" title="Call"><i class="fa fa-phone"></i></a><?php endif; ?>
                            <a class="go" href="<?= BASE_URL ?>/modules/finance/account.php?id=<?= (int)$d['accounts'][0]['id'] ?>" title="Open the account"><i class="fa fa-arrow-right"></i></a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <?php if ($canSend): ?><td></td><?php endif; ?>
                        <td colspan="2"><?= count($list) ?> debtor<?= count($list) === 1 ? '' : 's' ?> shown</td>
                        <?php foreach ($sum['age'] as $v): ?><td class="n"><?= e(number_format($v)) ?></td><?php endforeach; ?>
                        <td class="n"><?= e(number_format($sum['balance'])) ?></td>
                        <td colspan="2"></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </form>
    <p class="db-note"><i class="fa fa-circle-info"></i> From the Receivables book: each account's unpaid instalments, aged by their due dates. Amounts in KES.</p>
    <?php endif; ?>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
