<?php
/**
 * A client's statement of account, on the company's letterhead.
 *
 * One ledger per account the client has with us, each with an opening
 * balance (everything before the period), the lines in the period with a
 * running balance, and a closing balance:
 *   service     workshop invoices and the payments against them;
 *   vehicle     each car purchase: the agreed price, deposits, and the balance
 *               settled on delivery or moved to a finance plan;
 *   charges     registration and the like on a purchase;
 *   finance     each plan's instalments as they fall due, and the payments.
 * The figures come from caAccount() / caStatementLedgers() (_account.php), the
 * same as the client's account page, so the two always agree.
 *
 *   ?id=&from=&to=     the period (either end may be left open)
 *   &format=csv        the same as a spreadsheet
 *   POST email         sends it to the client's e-mail, and records that on
 *                      their account (Messages)
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/_account.php';
require_once __DIR__ . '/../../includes/report_doc.php';
require_once __DIR__ . '/../../includes/client_notify.php';
require_once __DIR__ . '/../../includes/mailer.php';
requireLogin();
canAccess('clients') || die('Access denied.');

$db = getDB();
$me = authUser();
$id = (int)($_GET['id'] ?? $_POST['id'] ?? 0);
if (!$id) redirect(BASE_URL . '/modules/clients/index.php');

try { $db->exec("ALTER TABLE clients ADD COLUMN kra_pin VARCHAR(20) NULL AFTER id_number"); } catch (\Throwable $_) {}
$client = $db->prepare("SELECT * FROM clients WHERE id=?");
$client->execute([$id]); $client = $client->fetch(PDO::FETCH_ASSOC);
if (!$client) { setFlash('error', 'Client not found.'); redirect(BASE_URL . '/modules/clients/index.php'); }

$day  = static fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : null;
$from = $day($_GET['from'] ?? $_POST['from'] ?? '');
$to   = $day($_GET['to'] ?? $_POST['to'] ?? '');
if ($from && $to && $from > $to) [$from, $to] = [$to, $from];

$A       = caAccount($db, $client);
$today   = $A['today'];
$ledgers = caStatementLedgers($db, $A, $from, $to);
$co      = rdCompany();
$h       = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
$fmtD    = static fn(?string $d) => $d ? date('j M Y', strtotime($d)) : '';
$m       = static fn($v) => number_format((float)$v, 2);

$period  = $from && $to ? $fmtD($from) . ' – ' . $fmtD($to)
         : ($from ? 'From ' . $fmtD($from) : ($to ? 'Up to ' . $fmtD($to) : 'All transactions'));
$asAt    = $to ?: $today;
$clientNo = 'CL-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT);
$ref      = 'ST-' . $id . '-' . date('Ymd', strtotime($asAt));

// The totals across every account.
$S = ['opening' => 0.0, 'debits' => 0.0, 'credits' => 0.0, 'adjust' => 0.0, 'closing' => 0.0];
foreach ($ledgers as $L) foreach ($S as $kk => $_) $S[$kk] += $L['ledger'][$kk];
$hasAdj = $S['adjust'] > 0.5;
// On finance plans, as at the statement date: overdue, and not yet due (owed,
// but on the schedule still to come). Both are inside the closing balance.
$overdue = 0.0; $future = 0.0;
foreach ($A['credit'] as $a) { $x = caPlanAsAt($a, $asAt, $today); $overdue += $x['overdue']; $future += $x['future']; }

$qs = static function (array $extra = []) use ($id, $from, $to): string {
    return 'statement.php?' . http_build_query(array_filter(['id' => $id, 'from' => $from, 'to' => $to] + $extra, static fn($v) => $v !== null && $v !== ''));
};

/* ── The spreadsheet ──────────────────────────────────────────────────────── */
if (($_GET['format'] ?? '') === 'csv') {
    $name = 'statement-' . preg_replace('/[^a-z0-9]+/i', '-', strtolower((string)$client['name'])) . '-' . ($from ?: 'start') . '-to-' . $asAt . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, [$co['name'] . ' — Statement of account']);
    fputcsv($out, ['Client', $client['name'], 'Client no.', $clientNo]);
    fputcsv($out, ['Period', $period, 'Reference', $ref]);
    fputcsv($out, ['Generated', $fmtD($today), 'By', $me['name'] ?? '']);
    fputcsv($out, []);
    fputcsv($out, ['Account', 'Opening balance', 'Charged', 'Paid', 'Adjustments', 'Closing balance']);
    foreach ($ledgers as $L) fputcsv($out, [$L['title'] . ' — ' . $L['sub'], round($L['ledger']['opening'], 2), round($L['ledger']['debits'], 2), round($L['ledger']['credits'], 2), round($L['ledger']['adjust'], 2), round($L['ledger']['closing'], 2)]);
    fputcsv($out, ['All accounts', round($S['opening'], 2), round($S['debits'], 2), round($S['credits'], 2), round($S['adjust'], 2), round($S['closing'], 2)]);
    if ($overdue > 0.5 || $future > 0.5) fputcsv($out, ['Of the closing balance, on finance plans', 'Overdue', round($overdue, 2), 'Not yet due', round($future, 2)]);
    foreach ($ledgers as $L) {
        fputcsv($out, []);
        fputcsv($out, [$L['title'] . ' — ' . $L['sub']]);
        fputcsv($out, ['Date', 'Reference', 'Description', 'Charged', 'Paid', 'Balance']);
        if ($from) fputcsv($out, [$from, '', 'Opening balance', '', '', round($L['ledger']['opening'], 2)]);
        foreach ($L['ledger']['rows'] as $r) fputcsv($out, [substr((string)$r['date'], 0, 10), $r['ref'], $r['desc'], $r['debit'] ? round($r['debit'], 2) : '', $r['credit'] ? round($r['credit'], 2) : '', round($r['balance'], 2)]);
        fputcsv($out, ['', '', 'Closing balance', round($L['ledger']['debits'], 2), round($L['ledger']['credits'] + $L['ledger']['adjust'], 2), round($L['ledger']['closing'], 2)]);
    }
    fclose($out);
    exit;
}

/* ── E-mail it to the client ──────────────────────────────────────────────── */
$mailNote = null;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['email_statement'])) {
    $email = trim((string)$client['email']);
    $avail = cnChannels($client)['email'];
    if (!$avail['ok']) {
        $mailNote = ['bad', 'Not sent: ' . $avail['why'] . '.'];
    } else {
        $first = cpFirstName((string)$client['name']);
        $row = static fn($c) => '<td style="padding:7px 10px;border-bottom:1px solid #e2e8f0;' . $c . '">';
        $html = '<p>Dear ' . $h($first) . ',</p><p>Please find your statement of account with ' . $h($co['name']) . ' below, for <b>' . $h($period) . '</b>.</p>';
        $html .= '<table style="width:100%;border-collapse:collapse;font-size:13px;margin:14px 0"><tr style="background:#1d4ed8;color:#fff">'
               . '<th style="text-align:left;padding:8px 10px">Account</th><th style="text-align:right;padding:8px 10px">Opening</th><th style="text-align:right;padding:8px 10px">Charged</th>'
               . '<th style="text-align:right;padding:8px 10px">Paid</th><th style="text-align:right;padding:8px 10px">Balance</th></tr>';
        foreach ($ledgers as $L) {
            $html .= '<tr>' . $row('') . '<b>' . $h($L['title']) . '</b><br><span style="color:#64748b;font-size:12px">' . $h($L['sub']) . '</span></td>'
                   . $row('text-align:right') . $m($L['ledger']['opening']) . '</td>' . $row('text-align:right') . $m($L['ledger']['debits']) . '</td>'
                   . $row('text-align:right;color:#047857') . $m($L['ledger']['credits'] + $L['ledger']['adjust']) . '</td>' . $row('text-align:right;font-weight:700') . $m($L['ledger']['closing']) . '</td></tr>';
        }
        $html .= '<tr style="background:#eff6ff;font-weight:800">' . $row('') . 'All accounts (KES)</td>' . $row('text-align:right') . $m($S['opening']) . '</td>'
               . $row('text-align:right') . $m($S['debits']) . '</td>' . $row('text-align:right') . $m($S['credits'] + $S['adjust']) . '</td>' . $row('text-align:right') . $m($S['closing']) . '</td></tr></table>';
        $html .= '<p style="font-size:15px">' . ($S['closing'] > 0.5 ? 'Balance owed as at ' . $h($fmtD($asAt)) . ': <b>KES ' . $m($S['closing']) . '</b>'
               : ($S['closing'] < -0.5 ? 'Your account is in credit by <b>KES ' . $m(-$S['closing']) . '</b>.' : 'Your account is fully settled. Thank you.')) . '</p>';
        if ($overdue > 0.5 || $future > 0.5) $html .= '<p style="color:#475569;font-size:12.5px">Of this, on your finance plan' . (count($A['credit']) > 1 ? 's' : '') . ': '
            . ($overdue > 0.5 ? '<b style="color:#be123c">KES ' . $m($overdue) . ' overdue</b>' : 'nothing overdue') . ($future > 0.5 ? ', and KES ' . $m($future) . ' in instalments not yet due' : '') . '.</p>';
        foreach ($ledgers as $L) {
            if (!$L['ledger']['rows']) continue;
            $html .= '<h3 style="font-size:14px;margin:20px 0 6px;color:#1d4ed8">' . $h($L['title']) . ' <span style="color:#64748b;font-weight:400">· ' . $h($L['sub']) . '</span></h3>'
                   . '<table style="width:100%;border-collapse:collapse;font-size:12.5px"><tr style="background:#f1f5f9;color:#475569">'
                   . '<th style="text-align:left;padding:6px 8px">Date</th><th style="text-align:left;padding:6px 8px">Details</th><th style="text-align:right;padding:6px 8px">Charged</th><th style="text-align:right;padding:6px 8px">Paid</th><th style="text-align:right;padding:6px 8px">Balance</th></tr>';
            if ($from) $html .= '<tr><td style="padding:6px 8px;border-bottom:1px solid #e2e8f0">' . $h($fmtD($from)) . '</td><td style="padding:6px 8px;border-bottom:1px solid #e2e8f0"><i>Opening balance</i></td><td></td><td></td><td style="text-align:right;padding:6px 8px;border-bottom:1px solid #e2e8f0">' . $m($L['ledger']['opening']) . '</td></tr>';
            foreach (array_slice($L['ledger']['rows'], 0, 80) as $r) {
                $html .= '<tr><td style="padding:6px 8px;border-bottom:1px solid #e2e8f0;white-space:nowrap">' . $h($fmtD((string)$r['date'])) . '</td>'
                       . '<td style="padding:6px 8px;border-bottom:1px solid #e2e8f0">' . $h($r['desc']) . ($r['ref'] !== '' ? ' <span style="color:#94a3b8">' . $h($r['ref']) . '</span>' : '') . '</td>'
                       . '<td style="text-align:right;padding:6px 8px;border-bottom:1px solid #e2e8f0">' . ($r['debit'] ? $m($r['debit']) : '') . '</td>'
                       . '<td style="text-align:right;padding:6px 8px;border-bottom:1px solid #e2e8f0;color:#047857">' . ($r['credit'] ? $m($r['credit']) : '') . '</td>'
                       . '<td style="text-align:right;padding:6px 8px;border-bottom:1px solid #e2e8f0">' . $m($r['balance']) . '</td></tr>';
            }
            $html .= '</table>';
        }
        $html .= '<p style="margin-top:20px">You can see your account, invoices and receipts at any time in your client portal.</p>'
               . '<p style="margin-top:14px"><a class="btn" href="' . $h(BASE_URL . '/client/login.php') . '">OPEN MY CLIENT PORTAL</a></p>'
               . '<p style="color:#64748b;font-size:12px;margin-top:18px">If anything on this statement looks wrong, just reply to this e-mail and we will look into it. Reference ' . $h($ref) . '.</p>';
        $subject = 'Your statement of account — ' . $period;
        $res = sendMail($email, (string)$client['name'], $subject, mailTemplate('Statement of account', $html), 'client_statement', $id);
        $ok  = !empty($res['ok']);
        cnLog($db, $id, 'email', 'statement', $subject, 'Statement for ' . $period . '. Balance ' . ($S['closing'] < -0.5 ? 'in credit KES ' . $m(-$S['closing']) : 'KES ' . $m($S['closing'])) . '.',
              $email, $ok ? 'sent' : 'failed', (string)($res['error'] ?? ''), (int)($me['id'] ?? 0) ?: null);
        logActivity('notify', 'clients', $id, 'Statement (' . $period . ') e-mailed to the client: ' . ($ok ? 'sent' : 'failed'));
        $mailNote = $ok ? ['ok', 'Statement e-mailed to ' . $email . '.'] : ['bad', 'The e-mail did not go: ' . ($res['error'] ?? 'unknown error') . '.'];
    }
    // Back to the statement by GET, so a refresh does not send it again.
    $_SESSION['_stmt_note'] = $mailNote;
    redirect(BASE_URL . '/modules/clients/' . $qs());
}
if (!empty($_SESSION['_stmt_note'])) { $mailNote = $_SESSION['_stmt_note']; unset($_SESSION['_stmt_note']); }

// Periods to pick from.
$t0 = strtotime($today);
$presets = [
    'This month'     => [date('Y-m-01', $t0), $today],
    'Last month'     => [date('Y-m-01', strtotime('first day of last month', $t0)), date('Y-m-t', strtotime('first day of last month', $t0))],
    'This year'      => [date('Y-01-01', $t0), $today],
    'Last year'      => [date('Y-01-01', strtotime('-1 year', $t0)), date('Y-12-31', strtotime('-1 year', $t0))],
    'Last 12 months' => [date('Y-m-d', strtotime('-12 months +1 day', $t0)), $today],
    'All time'       => [null, null],
];
$manager = null;
foreach ($A['leads'] as $l) if (!empty($l['manager_name'])) { $manager = $l['manager_name']; break; }
$mailOk = cnChannels($client)['email']['ok'];
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $h($co['name']) ?> — Statement — <?= $h($client['name']) ?> — <?= $h($period) ?></title>
<link href="<?= BASE_URL ?>/assets/vendor/inter/inter.css?v=1" rel="stylesheet">
<link href="<?= BASE_URL ?>/assets/vendor/fontawesome/css/all.min.css?v=6.5.0" rel="stylesheet">
<?= rdStyles($co['name'] . ' · Statement of account · ' . $client['name'] . ' · ' . $ref) ?>
<style>
/* This statement's own: the period picker in the bar, the balance plate, the ledgers. */
body { padding-top: 124px; }
.bar { flex-wrap: wrap; row-gap: 8px; }
.bar .per { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; width: 100%; }
.bar .per a { height: 30px; padding: 0 11px; font-size: 12px; border-radius: 8px; }
.bar .per a.on { background: #fff; color: #0f172a; border-color: #fff; }
.bar .per form { display: flex; gap: 6px; align-items: center; margin-left: auto; }
.bar .per input { height: 30px; border-radius: 8px; border: 1px solid rgba(255,255,255,.25); background: rgba(255,255,255,.08); color: #fff; padding: 0 8px; font: 500 12px Inter, sans-serif; color-scheme: dark; }
.bar .per button { height: 30px; padding: 0 12px; font-size: 12px; border-radius: 8px; }
.bar .mail { background: #059669; border-color: transparent; }
.bar .mail[disabled] { opacity: .45; cursor: not-allowed; }
.note { max-width: 210mm; margin: 0 auto 12px; padding: 10px 14px; border-radius: 10px; font-size: 13px; font-weight: 600; }
.note.ok { background: #dcfce7; color: #065f46; } .note.bad { background: #fee2e2; color: #991b1b; }
.plate { display: grid; grid-template-columns: 1.2fr 1fr; gap: 0; border-radius: 10px; overflow: hidden; border: 1px solid var(--line); margin-bottom: 14px; }
.plate .l { padding: 12px 14px; background: linear-gradient(135deg, #0f172a, #1e3a8a); color: #fff; }
.plate .l small { display: block; font-size: 7pt; font-weight: 700; letter-spacing: .14em; text-transform: uppercase; opacity: .7; }
.plate .l > b { display: block; font-size: 20pt; font-weight: 800; letter-spacing: -.01em; margin-top: 2px; white-space: nowrap; }
.plate .l span { font-size: 8pt; opacity: .85; }
.plate .l .od { color: #fda4af; font-weight: 800; }
.plate .r { padding: 10px 14px; display: grid; grid-template-columns: 1fr 1fr; gap: 6px 14px; align-content: center; background: var(--soft); }
.plate .r small { display: block; font-size: 6.6pt; font-weight: 700; letter-spacing: .1em; text-transform: uppercase; color: var(--ink-3); }
.plate .r b { font-size: 10pt; font-weight: 800; color: var(--ink); }
.led h2 small { font-size: 8pt; font-weight: 600; letter-spacing: 0; text-transform: none; color: var(--ink-3); }
.led td.d { white-space: nowrap; color: var(--ink-2); }
.led td.ref { white-space: nowrap; font-weight: 700; }
.led tr.open td { font-style: italic; color: var(--ink-2); background: #f8fafc !important; }
.cr { color: #0a7a5a; }
.acc td b { display: block; }
.sch td, .sch th { font-size: 7.8pt; padding: 4px 7px; }
.sch th { background: #475569; }
@media print { body { padding-top: 0; } .note { display: none; } }
</style>
</head>
<body>

<div class="bar">
    <a href="<?= BASE_URL ?>/modules/clients/view.php?id=<?= $id ?>"><i class="fa fa-arrow-left"></i>Back to the client</a>
    <div class="sp"><b>Statement of account</b> <span><?= $h($client['name']) ?> · <?= $h($period) ?></span></div>
    <a href="<?= $h($qs(['format' => 'csv'])) ?>"><i class="fa fa-file-excel"></i>Spreadsheet</a>
    <form method="POST" action="<?= $h($qs()) ?>" style="margin:0" onsubmit="return confirm('E-mail this statement to <?= $h(addslashes((string)$client['email'])) ?>?')">
        <?= csrfField() ?><input type="hidden" name="email_statement" value="1">
        <button class="mail" <?= $mailOk ? '' : 'disabled title="' . $h(cnChannels($client)['email']['why']) . '"' ?>><i class="fa fa-envelope"></i>E-mail to client</button>
    </form>
    <button type="button" class="go" onclick="window.print()"><i class="fa fa-file-pdf"></i>Download PDF</button>
    <div class="per">
        <?php foreach ($presets as $lbl => [$f, $t]): $on = $f === $from && $t === $to; ?>
        <a href="<?= $h('statement.php?' . http_build_query(array_filter(['id' => $id, 'from' => $f, 'to' => $t]))) ?>" class="<?= $on ? 'on' : '' ?>"><?= $h($lbl) ?></a>
        <?php endforeach; ?>
        <form method="GET" action="statement.php">
            <input type="hidden" name="id" value="<?= $id ?>">
            <input type="date" name="from" value="<?= $h($from) ?>" aria-label="From">
            <input type="date" name="to" value="<?= $h($to) ?>" aria-label="To">
            <button class="go">Show</button>
        </form>
    </div>
</div>
<?php if ($mailNote): ?><div class="note <?= $mailNote[0] ?>"><?= $h($mailNote[1]) ?></div><?php endif; ?>
<p class="tip">In the print window choose <b>Save as PDF</b> as the destination. For a clean page, open <b>More settings</b> and untick <b>Headers and footers</b>.</p>

<main class="sheet">
    <?php rdLetterhead($co); ?>

    <div class="title">
        <div>
            <h1>Statement of Account</h1>
            <p><?= $h($client['name']) ?></p>
        </div>
        <span class="badge"><?= $h($period) ?></span>
    </div>

    <div class="meta">
        <div><small>Client</small><b><?= $h($client['name']) ?></b></div>
        <div><small>Client no.</small><b><?= $h($clientNo) ?></b></div>
        <div><small>Statement date</small><b><?= $h($fmtD($today)) ?></b></div>
        <div><small>Phone</small><b><?= $h($client['phone'] ?: '—') ?></b></div>
        <div><small>E-mail</small><b><?= $h($client['email'] ?: '—') ?></b></div>
        <div><small>Reference</small><b><?= $h($ref) ?></b></div>
        <div><small>ID / KRA PIN</small><b><?= $h(implode(' · ', array_filter([trim((string)($client['id_number'] ?? '')), trim((string)($client['kra_pin'] ?? ''))])) ?: '—') ?></b></div>
        <div><small>Period</small><b><?= $h($period) ?></b></div>
        <div><small>Account manager</small><b><?= $h($manager ?: '—') ?></b></div>
    </div>

    <div class="plate">
        <div class="l">
            <small><?= $S['closing'] < -0.5 ? 'In credit' : 'Balance owed' ?> as at <?= $h($fmtD($asAt)) ?></small>
            <b>KES <?= $m(abs($S['closing'])) ?></b>
            <span><?= $S['closing'] > 0.5 ? 'Across all accounts below' : ($S['closing'] < -0.5 ? 'Paid in advance' : 'Fully settled — thank you') ?><?= $overdue > 0.5 ? ' · <strong class="od">KES ' . $m($overdue) . ' overdue</strong>' : '' ?><?= $future > 0.5 ? ' · KES ' . $m($future) . ' of instalments not yet due' : '' ?></span>
        </div>
        <div class="r">
            <div><small>Opening balance</small><b><?= $m($S['opening']) ?></b></div>
            <div><small>Charged in period</small><b><?= $m($S['debits']) ?></b></div>
            <div><small>Paid in period</small><b class="cr"><?= $m($S['credits']) ?></b><?= $hasAdj ? '<small style="text-transform:none;letter-spacing:0">+ ' . $m($S['adjust']) . ' adjustments</small>' : '' ?></div>
            <div><small>Closing balance</small><b><?= $m($S['closing']) ?></b></div>
        </div>
    </div>

    <?php if ($ledgers): ?>
    <h2>Summary by account</h2>
    <table class="acc">
        <thead><tr><th>Account</th><th class="r">Opening</th><th class="r">Charged</th><th class="r">Paid</th><?php if ($hasAdj): ?><th class="r">Adjust.</th><?php endif; ?><th class="r">Closing</th></tr></thead>
        <tbody>
        <?php foreach ($ledgers as $L): $g = $L['ledger']; ?>
        <tr>
            <td><b><?= $h($L['title']) ?></b><small><?= $h($L['sub']) ?></small></td>
            <td class="r"><?= $m($g['opening']) ?></td>
            <td class="r"><?= $m($g['debits']) ?></td>
            <td class="r cr"><?= $m($g['credits']) ?></td>
            <?php if ($hasAdj): ?><td class="r"><?= $g['adjust'] > 0.5 ? $m($g['adjust']) : '' ?></td><?php endif; ?>
            <td class="r"><b><?= $m($g['closing']) ?></b></td>
        </tr>
        <?php endforeach; ?>
        </tbody>
        <tfoot><tr><td>All accounts (KES)</td><td class="r"><?= $m($S['opening']) ?></td><td class="r"><?= $m($S['debits']) ?></td><td class="r"><?= $m($S['credits']) ?></td><?php if ($hasAdj): ?><td class="r"><?= $m($S['adjust']) ?></td><?php endif; ?><td class="r"><?= $m($S['closing']) ?></td></tr></tfoot>
    </table>

    <?php foreach ($ledgers as $L): $g = $L['ledger']; ?>
    <section class="led">
        <h2><?= $h($L['title']) ?> <small><?= $h($L['sub']) ?></small></h2>
        <table>
            <thead><tr><th style="width:15%">Date</th><th style="width:15%">Reference</th><th>Details</th><th class="r" style="width:13%">Charged</th><th class="r" style="width:13%">Paid</th><th class="r" style="width:14%">Balance</th></tr></thead>
            <tbody>
            <?php if ($from): ?>
            <tr class="open"><td class="d"><?= $h($fmtD($from)) ?></td><td></td><td>Opening balance brought forward</td><td></td><td></td><td class="r"><?= $m($g['opening']) ?></td></tr>
            <?php endif; ?>
            <?php foreach ($g['rows'] as $r): ?>
            <tr>
                <td class="d"><?= $h($fmtD((string)$r['date'])) ?></td>
                <td class="ref"><?= $h($r['ref'] ?: '—') ?></td>
                <td><?= $h($r['desc']) ?></td>
                <td class="r"><?= $r['debit'] ? $m($r['debit']) : '' ?></td>
                <td class="r cr"><?= $r['credit'] ? $m($r['credit']) : '' ?></td>
                <td class="r"><?= $m($r['balance']) ?></td>
            </tr>
            <?php endforeach; ?>
            <?php if (!$g['rows']): ?><tr><td colspan="6" class="c" style="color:var(--ink-3)">No transactions in this period.</td></tr><?php endif; ?>
            </tbody>
            <tfoot><tr><td colspan="3">Closing balance</td><td class="r"><?= $m($g['debits']) ?></td><td class="r"><?= $m($g['credits'] + $g['adjust']) ?></td><td class="r"><?= $m($g['closing']) ?></td></tr></tfoot>
        </table>
        <?php if (!empty($L['credit']['schedule'])): $a = $L['credit']; $x = caPlanAsAt($a, $asAt, $today); ?>
        <h3 style="margin:10px 0 5px">Instalment schedule <span style="font-weight:600;color:var(--ink-3)">· <?= (int)count($a['schedule']) ?> instalments<?= $x['overdue'] > 0.5 ? ' · <span class="neg">KES ' . $m($x['overdue']) . ' overdue as at ' . $h($fmtD($asAt)) . '</span>' : '' ?></span></h3>
        <table class="sch">
            <thead><tr><th style="width:8%">#</th><th>Due</th><th class="r">Amount</th><th class="r">Paid</th><th class="r">Left</th><th class="c">Status</th></tr></thead>
            <tbody>
            <?php foreach ($a['schedule'] as $s2): $amt = (float)$s2['amount'] + (float)($s2['penalty_charged'] ?? 0); $lf = max(0, $amt - (float)$s2['amount_paid']);
                $stt = $lf <= 0.5 ? ['Paid', 'ok'] : ($s2['due_date'] < $today ? ['Overdue', 'bad'] : ((float)$s2['amount_paid'] > 0 ? ['Part paid', 'mute'] : ['Due', 'mute'])); ?>
            <tr class="<?= $stt[1] === 'bad' ? 'red' : '' ?>"><td><?= (int)$s2['seq'] ?></td><td><?= $h($fmtD((string)$s2['due_date'])) ?></td><td class="r"><?= $m($amt) ?></td><td class="r cr"><?= $m($s2['amount_paid']) ?></td><td class="r"><?= $m($lf) ?></td><td class="c"><span class="chip <?= $stt[1] ?>"><?= $stt[0] ?></span></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </section>
    <?php endforeach; ?>
    <?php else: ?>
    <div class="empty" style="margin-top:14px">No invoices, purchases or payments on this client's account yet.</div>
    <?php endif; ?>

    <div class="notes">
        <p><b>Notes.</b> Amounts are in Kenya Shillings. A positive balance is owed to <?= $h($co['name']) ?>; a negative one is in the client's favour.</p>
        <?php if ($A['credit']): ?><p>A car bought on finance is shown as one account, from the price to the last instalment; its balance is what is left to pay on the plan, due or not yet due. The instalment schedule under it shows what falls due when<?= $overdue > 0.5 ? ', and what is overdue' : '' ?>.</p><?php endif; ?>
        <p>Please quote your client number <b><?= $h($clientNo) ?></b> with any payment. If anything here looks wrong, contact us<?= $co['phone'] !== '' ? ' on ' . $h($co['phone']) : '' ?><?= $co['email'] !== '' ? ' or ' . $h($co['email']) : '' ?> and we will put it right.</p>
    </div>

    <?php rdSignoff((string)($me['name'] ?? ''), ['Checked by (Accounts)', 'Received by (Client)']); ?>

    <div class="foot"><span><?= $h($co['name']) ?> · Statement of account · <?= $h($ref) ?></span><span>Generated <?= $h($fmtD($today)) ?></span></div>
</main>
</body>
</html>
