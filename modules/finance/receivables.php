<?php
/**
 * The receivables book — every car sold on credit, and what is still owed.
 *
 * This is the finance team's spreadsheet, kept by the system: a row per buyer
 * with the account manager, the registration, the last payment, the balance
 * and the notes, which used to be maintained by hand because the credit
 * agreements could only be reached one at a time from inside their own lead.
 *
 * The page, top to bottom:
 *   the banner      what is outstanding on the book picked (a year's credits,
 *                   or every year), what of it is overdue, what falls due in
 *                   the next seven days, what came in this month, what is with
 *                   the lawyers and how many accounts have cleared; and how old
 *                   the money is (not yet due, 1–30, 31–60, 61–90, over 90 days)
 *   the controls    standing (overdue, due soon, on schedule, with lawyers,
 *                   cleared) with counts, account manager, a search, the sort,
 *                   list or cards, and the list as a spreadsheet
 *   the accounts    a list (the default): buyer and car, manager, how much is
 *                   repaid, when it is next due or how late it is, what is
 *                   outstanding and overdue, the standing, and quick ways to
 *                   reach the buyer; or the cards, each led by the car's photo
 *
 * Ordered worst first by default, which is the order the work is done in: the
 * accounts with the lawyers, then the longest overdue, then whatever falls due
 * next. Nothing is paginated — the book is the size of the book.
 *
 * The book is opened a year at a time (the year the credit was issued), or
 * every year at once; until one is picked, the page offers the years.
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

$db = getDB();
creditMigrate($db);

$yearRaw = trim((string)($_GET['year'] ?? ''));
$yearFilter = 0;
if (preg_match('/^\d{4}$/', $yearRaw)) {
    $yearFilter = (int)$yearRaw;
} elseif ($yearRaw !== 'all') {
    $yearRaw = '';
}
$needsYearPick = ($yearRaw === '');
$runningOnly = $yearFilter > 0;

$standings = $runningOnly
    ? ['' => 'All uncleared', 'overdue' => 'Overdue', 'due_soon' => 'Due soon', 'on_schedule' => 'On schedule', 'legal' => 'With lawyers']
    : ['' => 'Every account', 'overdue' => 'Overdue', 'due_soon' => 'Due soon', 'on_schedule' => 'On schedule', 'legal' => 'With lawyers', 'cleared' => 'Cleared'];

$reqStanding = (string)($_GET['standing'] ?? '');
if (!isset($standings[$reqStanding])) $reqStanding = '';
$sorts = ['worst' => 'Worst first', 'balance' => 'Owe the most', 'due' => 'Due soonest', 'name' => 'Name A–Z', 'paid' => 'Paid most recently'];
$sort  = isset($sorts[$_GET['sort'] ?? '']) ? (string)$_GET['sort'] : 'worst';
$view  = ($_GET['view'] ?? '') === 'cards' ? 'cards' : 'list';

$f = [
    'q'            => trim((string)($_GET['q'] ?? '')),
    'standing'     => $reqStanding,
    'manager'      => (int)($_GET['manager'] ?? 0),
    'year'         => $yearFilter,
    'running_only' => $runningOnly,
];

$yearSummary = creditYearsSummary($db);
$book = []; $all = []; $totals = creditBookTotals([]); $counts = []; $managers = [];
$aging = ['0' => 0.0, '30' => 0.0, '60' => 0.0, '90' => 0.0, '91' => 0.0];
$due7 = 0.0; $due7n = 0; $collected = 0.0; $collectedN = 0;

if (!$needsYearPick) {
    $book   = creditBook($db, $f);
    $all    = creditBook($db, ['year' => $yearFilter, 'running_only' => $runningOnly]); // for the banner & counts
    $totals = creditBookTotals($all);
    foreach ($all as $r) {
        $k = $r['standing']['key'];
        $counts[$k] = ($counts[$k] ?? 0) + 1;
    }
    $managers = finRowsSafe($db, "SELECT DISTINCT u.id, u.name FROM credit_agreements a
                                    JOIN users u ON u.id = a.account_manager_id
                                ORDER BY u.name");

    // How old the money is, what falls due this week, and what came in this
    // month, over the accounts on the book picked. One query each, not one per
    // account.
    $openIds = []; $allIds = [];
    foreach ($all as $r) {
        $allIds[] = (int)$r['id'];
        if ($r['standing']['key'] !== 'cleared') $openIds[] = (int)$r['id'];
    }
    if ($openIds) {
        $in = implode(',', array_fill(0, count($openIds), '?'));
        foreach (finRowsSafe($db, "SELECT CASE WHEN due_date >= CURDATE() THEN 'b0'
                                               WHEN DATEDIFF(CURDATE(), due_date) <= 30 THEN 'b30'
                                               WHEN DATEDIFF(CURDATE(), due_date) <= 60 THEN 'b60'
                                               WHEN DATEDIFF(CURDATE(), due_date) <= 90 THEN 'b90' ELSE 'b91' END AS b,
                                          SUM(amount - amount_paid) AS t
                                     FROM credit_installments
                                    WHERE agreement_id IN ($in) AND amount - amount_paid > 0.009
                                 GROUP BY b", $openIds) as $a) {
            $aging[substr((string)$a['b'], 1)] = (float)$a['t'];
        }
        $d = finRowsSafe($db, "SELECT COALESCE(SUM(amount - amount_paid), 0) AS t, COUNT(*) AS n
                                 FROM credit_installments
                                WHERE agreement_id IN ($in) AND amount - amount_paid > 0.009
                                  AND due_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 7 DAY", $openIds)[0] ?? [];
        $due7 = (float)($d['t'] ?? 0); $due7n = (int)($d['n'] ?? 0);
    }
    if ($allIds) {
        $in = implode(',', array_fill(0, count($allIds), '?'));
        $c = finRowsSafe($db, "SELECT COALESCE(SUM(amount), 0) AS t, COUNT(*) AS n FROM credit_payments
                                WHERE voided_at IS NULL AND agreement_id IN ($in)
                                  AND paid_on >= DATE_FORMAT(CURDATE(), '%Y-%m-01')", $allIds)[0] ?? [];
        $collected = (float)($c['t'] ?? 0); $collectedN = (int)($c['n'] ?? 0);
    }

    // The order asked for. "Worst first" is the book's own order.
    if ($sort !== 'worst') {
        usort($book, match ($sort) {
            'balance' => static fn($a, $b) => (float)$b['balance'] <=> (float)$a['balance'],
            'due'     => static fn($a, $b) => strcmp((string)($a['next_due'] ?: '9999'), (string)($b['next_due'] ?: '9999')),
            'name'    => static fn($a, $b) => strcasecmp((string)$a['buyer'], (string)$b['buyer']),
            default   => static fn($a, $b) => strcmp((string)$b['last_paid_on'], (string)$a['last_paid_on']),
        });
    }
}

$now     = (string)$db->query("SELECT DATE_FORMAT(NOW(), '%e %b %Y, %H:%i')")->fetchColumn();
// Today, once: MySQL's date, not PHP's (PHP runs UTC on this host, MySQL EAT).
$todayTs = strtotime((string)$db->query("SELECT CURDATE()")->fetchColumn());
$cfg     = creditReminderConfig();

$rbUrl = static function (array $overrides = []) use ($yearRaw, $f, $sort, $view): string {
    $params = array_merge([
        'year'     => $yearRaw,
        'standing' => $f['standing'],
        'q'        => $f['q'],
        'manager'  => $f['manager'] ?: '',
        'sort'     => $sort === 'worst' ? '' : $sort,
        'view'     => $view === 'list' ? '' : $view,
    ], $overrides);
    $params = array_filter($params, static fn($v) => $v !== '' && $v !== null);
    return '?' . http_build_query($params);
};

// ── The list as a spreadsheet ────────────────────────────────────────────────
if (!$needsYearPick && ($_GET['format'] ?? '') === 'csv') {
    $name = 'receivables-' . ($yearFilter ?: 'all-years') . ($f['standing'] !== '' ? '-' . $f['standing'] : '') . '.csv';
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Reference', 'Buyer', 'Phone', 'Vehicle', 'Registration', 'Account manager', 'Standing', 'Issued',
                   'Repayable', 'Paid', 'Outstanding', 'Overdue', 'Days late', 'Next due', 'Next amount', 'Last paid']);
    foreach ($book as $r) {
        fputcsv($out, [$r['reference'], $r['buyer'], $r['phone'], $r['car'], $r['registration_number'], $r['manager_name'],
                       $r['standing']['label'], $r['issued_year'], round((float)$r['due_total'], 2), round((float)$r['paid_total'], 2),
                       round((float)$r['balance'], 2), round((float)$r['overdue_amount'], 2), (int)$r['days_over'],
                       $r['next_due'], $r['next_amount'] !== null ? round((float)$r['next_amount'], 2) : '', $r['last_paid_on']]);
    }
    fclose($out);
    exit;
}

$pageTitle = 'Receivables';

// The year picker, as a pop-up for changing years once the book is open.
ob_start();
?>
<style>
#rbYearModal .modal-content{background:#ffffff !important;color:#101828 !important;border:1px solid #d0d9e8 !important;border-radius:18px !important;box-shadow:0 24px 60px rgba(15,23,42,.32) !important}
#rbYearModal .modal-content::before,#rbYearModal .modal-content::after{display:none !important}
[data-theme="dark"] #rbYearModal .modal-content{background:#101a30 !important;color:#e6edf7 !important;border:1px solid #2a3f66 !important;box-shadow:0 24px 60px rgba(0,0,0,.65) !important}
#rbYearModal .modal-header{border-bottom:1px solid #e6edf9;padding:16px 20px}
[data-theme="dark"] #rbYearModal .modal-header{border-bottom-color:#24365a}
#rbYearModal .modal-sub{font-size:12.5px;color:#667085}
[data-theme="dark"] #rbYearModal .modal-sub{color:#9fb0c8}
#rbYearModal .modal-body{padding:18px 20px 20px}
</style>
<div class="modal fade" id="rbYearModal" tabindex="-1" aria-labelledby="rbYearModalH" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <div>
                    <h5 class="modal-title mb-1" id="rbYearModalH"><i class="fa fa-calendar-days me-2" style="color:#2563eb"></i>Which book?</h5>
                    <div class="modal-sub">The year the credit was issued, or every year at once.</div>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="rv-years">
                    <?php foreach ($yearSummary as $ys): $yNum = (int)$ys['year']; ?>
                    <a class="rv-year<?= $yearFilter === $yNum ? ' on' : '' ?>" href="<?= e($rbUrl(['year' => (string)$yNum, 'standing' => $f['standing'] === 'cleared' ? '' : $f['standing']])) ?>">
                        <span class="y"><?= $yNum ?></span>
                        <span class="n"><?= (int)$ys['running'] ?> not cleared</span>
                        <b>KES <?= e(finShort((float)$ys['outstanding'])) ?></b>
                    </a>
                    <?php endforeach; ?>
                    <a class="rv-year all<?= $yearRaw === 'all' ? ' on' : '' ?>" href="<?= e($rbUrl(['year' => 'all'])) ?>">
                        <span class="y"><i class="fa fa-layer-group"></i> All</span>
                        <span class="n">Every account, every year</span>
                        <b>Cleared ones too</b>
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>
<?php
$extraModal = ob_get_clean();

include __DIR__ . '/../../includes/header.php';
?>
<?php include __DIR__ . '/_style.php'; ?>

<style>
/* ── Receivables ─────────────────────────────────────────────────────────────
   Built on the finance tokens (--fin-*), so it reads the same by day and by
   night; the banner is the house navy and blue, the same in both. */
.rv{--rv-r:16px}
.rv .tnum{font-variant-numeric:tabular-nums}

/* The banner */
.rv-hero{position:relative;overflow:hidden;border-radius:22px;color:#e2e8f0;margin:6px 0 16px;
    background:radial-gradient(900px 340px at 95% -30%,rgba(59,130,246,.45),transparent 62%),
               radial-gradient(700px 300px at -10% 130%,rgba(14,165,233,.28),transparent 60%),
               linear-gradient(135deg,#07101f 0%,#0d1b38 52%,#15295a 100%);
    box-shadow:0 26px 60px -32px rgba(15,23,42,.75)}
.rv-hero::before{content:"";position:absolute;inset:0;opacity:.3;pointer-events:none;
    background-image:linear-gradient(rgba(255,255,255,.05) 1px,transparent 1px),linear-gradient(90deg,rgba(255,255,255,.05) 1px,transparent 1px);
    background-size:34px 34px;-webkit-mask-image:linear-gradient(100deg,#000,transparent 70%);mask-image:linear-gradient(100deg,#000,transparent 70%)}
.rv-hero > *{position:relative}
.rv-top{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;flex-wrap:wrap;padding:22px 26px 16px}
.rv-kick{display:inline-flex;align-items:center;gap:8px;font-size:11px;font-weight:700;letter-spacing:.14em;text-transform:uppercase;color:#93c5fd}
.rv-big{margin:6px 0 2px;font-size:clamp(28px,3.6vw,42px);font-weight:800;letter-spacing:-.03em;color:#fff;line-height:1.05}
.rv-big small{font-size:.42em;font-weight:700;color:#94a3b8;margin-right:6px;letter-spacing:.02em}
.rv-sub{font-size:13px;color:#a5b4c8}
.rv-acts{display:flex;gap:8px;flex-wrap:wrap}
.rv-btn{display:inline-flex;align-items:center;gap:8px;height:36px;padding:0 14px;border-radius:11px;font-size:12.5px;font-weight:650;white-space:nowrap;
    color:#e2e8f0 !important;text-decoration:none !important;background:rgba(255,255,255,.08);border:1px solid rgba(255,255,255,.16);cursor:pointer;
    transition:background-color .2s,border-color .2s,transform .2s}
.rv-btn:hover{background:rgba(255,255,255,.15);border-color:rgba(255,255,255,.28);transform:translateY(-1px)}
.rv-btn.pri{border-color:transparent;color:#fff !important;background:linear-gradient(135deg,#2563eb,#0ea5e9);box-shadow:0 10px 24px -12px rgba(37,99,235,.9)}
.rv-kpis{display:grid;grid-template-columns:repeat(5,minmax(0,1fr));border-top:1px solid rgba(255,255,255,.09);background:rgba(2,6,23,.25)}
.rv-kpi{padding:14px 20px 16px;min-width:0}
.rv-kpi + .rv-kpi{border-left:1px solid rgba(255,255,255,.08)}
.rv-kpi > small{display:flex;align-items:center;gap:6px;font-size:10.5px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#94a3b8;margin-bottom:5px}
.rv-kpi > b{display:block;font-size:clamp(17px,1.7vw,22px);font-weight:800;color:#fff;letter-spacing:-.02em;font-variant-numeric:tabular-nums;white-space:nowrap}
.rv-kpi > span{display:block;font-size:11.5px;color:#94a3b8;margin-top:3px}
.rv-kpi.bad > b{color:#fda4af}
.rv-kpi.good > b{color:#6ee7b7}
.rv-age{padding:14px 26px 18px;border-top:1px solid rgba(255,255,255,.08)}
.rv-age-h{display:flex;justify-content:space-between;align-items:center;gap:10px;margin-bottom:8px;font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:#94a3b8}
.rv-bar{display:flex;height:12px;border-radius:999px;overflow:hidden;gap:2px;background:rgba(255,255,255,.06)}
.rv-bar i{display:block;height:100%}
.rv-legend{display:flex;gap:6px 18px;flex-wrap:wrap;margin-top:9px;font-size:12px;color:#cbd5e1}
.rv-legend span{display:inline-flex;align-items:center;gap:7px}
.rv-legend i{width:9px;height:9px;border-radius:3px;display:inline-block}
.rv-legend b{color:#fff;font-variant-numeric:tabular-nums}
.ag0{background:#38bdf8}.ag30{background:#fbbf24}.ag60{background:#fb923c}.ag90{background:#f87171}.ag91{background:#e11d48}

/* The controls */
.rv-tools{display:flex;gap:10px;flex-wrap:wrap;align-items:center;justify-content:space-between;margin-bottom:12px}
.rv-chips{display:flex;gap:6px;flex-wrap:wrap}
.rv-chip{display:inline-flex;align-items:center;gap:7px;height:32px;padding:0 12px;border-radius:999px;font-size:12.5px;font-weight:650;text-decoration:none !important;
    color:var(--fin-ink-2) !important;background:var(--fin-surface);border:1px solid var(--fin-ring);transition:border-color .2s,color .2s}
.rv-chip:hover{border-color:var(--fin-in);color:var(--fin-in) !important}
.rv-chip .n{min-width:20px;height:19px;padding:0 6px;border-radius:999px;display:inline-grid;place-items:center;font-size:11px;background:var(--fin-plane);color:var(--fin-ink-2)}
.rv-chip.on{color:#fff !important;border-color:transparent;background:linear-gradient(135deg,#1d4ed8,#2563eb)}
.rv-chip.on .n{background:rgba(255,255,255,.22);color:#fff}
.rv-chip.hot:not(.on) .n{background:var(--fin-critical);color:#fff}
.rv-find{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
.rv-find .form-control,.rv-find .form-select{height:34px;border-radius:10px;font-size:13px}
.rv-search{position:relative}
.rv-search i{position:absolute;left:11px;top:50%;transform:translateY(-50%);font-size:12px;color:var(--fin-muted)}
.rv-search input{padding-left:30px;min-width:220px}
.rv-seg{display:inline-flex;padding:3px;border-radius:10px;background:var(--fin-plane);border:1px solid var(--fin-ring)}
.rv-seg a{display:inline-flex;align-items:center;gap:6px;height:28px;padding:0 10px;border-radius:8px;font-size:12px;font-weight:650;color:var(--fin-ink-2) !important;text-decoration:none !important}
.rv-seg a.on{background:var(--fin-surface);color:var(--fin-in) !important;box-shadow:0 1px 4px rgba(11,11,11,.1)}
.rv-ico-btn{display:inline-grid;place-items:center;width:34px;height:34px;border-radius:10px;border:1px solid var(--fin-ring);background:var(--fin-surface);color:var(--fin-ink-2) !important;text-decoration:none !important}
.rv-ico-btn:hover{color:var(--fin-in) !important;border-color:var(--fin-in)}

/* The list */
.rv-list{background:var(--fin-surface);border:1px solid var(--fin-ring);border-radius:var(--rv-r);overflow:hidden;container-type:inline-size}
.rv-row{display:grid;align-items:center;gap:10px 16px;padding:12px 18px;border-top:1px solid var(--fin-ring);text-decoration:none !important;color:var(--fin-ink);
    grid-template-columns:50px minmax(0,2fr) minmax(0,1fr) minmax(0,1.25fr) minmax(0,1.1fr) minmax(0,1.1fr) 118px 104px;transition:background-color .15s;position:relative}
.rv-row:first-child{border-top:0}
.rv-row.head{padding-top:10px;padding-bottom:10px;background:var(--fin-plane);font-size:10.5px;font-weight:700;letter-spacing:.07em;text-transform:uppercase;color:var(--fin-muted)}
.rv-row:not(.head):hover{background:var(--fin-plane)}
.rv-row::before{content:"";position:absolute;left:0;top:0;bottom:0;width:3px;background:var(--rv-tone,transparent)}
.rv-row.critical{--rv-tone:var(--fin-critical)}.rv-row.warning{--rv-tone:var(--fin-warning)}.rv-row.legal{--rv-tone:#7c3aed}.rv-row.good{--rv-tone:var(--fin-good)}
.rv-row .r{text-align:right}
.rv-ph{width:50px;height:38px;border-radius:9px;overflow:hidden;background:var(--fin-plane);display:grid;place-items:center;color:var(--fin-axis);font-size:16px}
.rv-ph img{width:100%;height:100%;object-fit:cover}
.rv-who{min-width:0}
.rv-who a{display:block;font-size:14px;font-weight:650;color:var(--fin-ink);text-decoration:none;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.rv-who a:hover{color:var(--fin-in)}
.rv-who span{display:block;font-size:12px;color:var(--fin-muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.rv-mgr{font-size:12.5px;color:var(--fin-ink-2);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.rv-prog small{display:flex;justify-content:space-between;font-size:11.5px;color:var(--fin-muted);margin-bottom:4px;gap:6px}
.rv-prog small b{color:var(--fin-ink);font-weight:700}
.rv-track{height:6px;border-radius:999px;background:var(--fin-plane);overflow:hidden}
.rv-track i{display:block;height:100%;border-radius:inherit;background:linear-gradient(90deg,#34d399,#059669)}
.rv-when b{display:block;font-size:13px;font-weight:650;color:var(--fin-ink)}
.rv-when span{display:block;font-size:11.5px;color:var(--fin-muted)}
.rv-when.late b{color:var(--fin-critical)}
.rv-money b{display:block;font-size:14px;font-weight:700;color:var(--fin-ink);font-variant-numeric:tabular-nums;white-space:nowrap}
.rv-money span{display:block;font-size:11.5px;color:var(--fin-critical);font-weight:650;white-space:nowrap}
.rv-pill{display:inline-flex;align-items:center;gap:6px;height:24px;padding:0 10px;border-radius:999px;font-size:11.5px;font-weight:700;white-space:nowrap;border:1px solid}
.rv-pill.good{color:var(--fin-up-good);background:rgba(12,163,12,.1);border-color:rgba(12,163,12,.25)}
.rv-pill.critical{color:var(--fin-critical);background:rgba(208,59,59,.1);border-color:rgba(208,59,59,.25)}
.rv-pill.warning{color:var(--fin-warning);background:rgba(250,178,25,.12);border-color:rgba(250,178,25,.3)}
.rv-pill.legal{color:#6d28d9;background:rgba(124,58,237,.1);border-color:rgba(124,58,237,.25)}
.rv-pill.neutral{color:var(--fin-ink-2);background:var(--fin-plane);border-color:var(--fin-ring)}
[data-theme="dark"] .rv-pill.legal{color:#c4b5fd}
.rv-do{display:flex;gap:5px;justify-content:flex-end}
.rv-do a{display:inline-grid;place-items:center;width:30px;height:30px;border-radius:9px;border:1px solid var(--fin-ring);background:var(--fin-surface);color:var(--fin-ink-2) !important;text-decoration:none !important;font-size:12.5px}
.rv-do a:hover{color:var(--fin-in) !important;border-color:var(--fin-in)}
.rv-do a.wa:hover{color:#16a34a !important;border-color:#16a34a}
.rv-do a.go{background:linear-gradient(135deg,#2563eb,#0ea5e9);border-color:transparent;color:#fff !important}
.rv-foot{display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;padding:11px 18px;border-top:1px solid var(--fin-ring);background:var(--fin-plane);font-size:12.5px;color:var(--fin-ink-2)}
.rv-foot b{color:var(--fin-ink);font-variant-numeric:tabular-nums}
@container (max-width:1050px){
    .rv-row{grid-template-columns:50px minmax(0,2fr) minmax(0,1.2fr) minmax(0,1.1fr) 118px 104px}
    .rv-row .rv-mgr,.rv-row .rv-prog,.rv-row.head > :nth-child(3),.rv-row.head > :nth-child(4){display:none}
}
@container (max-width:640px){
    .rv-row{grid-template-columns:44px minmax(0,1fr) auto;grid-template-areas:"ph who money" "ph when do"}
    .rv-row.head{display:none}
    .rv-row .rv-ph{grid-area:ph;width:44px}.rv-row .rv-who{grid-area:who}.rv-row .rv-money{grid-area:money}
    .rv-row .rv-when{grid-area:when}.rv-row .rv-do{grid-area:do}.rv-row .rv-st{display:none}
}

/* The cards */
.rv-cards{display:grid;gap:16px;grid-template-columns:repeat(auto-fill,minmax(270px,1fr))}
.rv-card{display:flex;flex-direction:column;overflow:hidden;text-decoration:none !important;background:var(--fin-surface);border:1px solid var(--fin-ring);border-radius:var(--rv-r);
    transition:box-shadow .2s,border-color .2s}
.rv-card:hover{border-color:var(--fin-in);box-shadow:0 12px 28px -14px rgba(11,11,11,.35)}
.rv-card.is-done{opacity:.7}
.rv-shot{position:relative;aspect-ratio:16/10;background:linear-gradient(135deg,#0f172a,#1e3a8a);overflow:hidden}
.rv-shot img{width:100%;height:100%;object-fit:cover;display:block}
.rv-shot .none{position:absolute;inset:0;display:grid;place-items:center;font-size:40px;color:rgba(255,255,255,.25)}
.rv-shot .rv-pill{position:absolute;top:10px;right:10px;background:rgba(15,23,42,.78);border-color:rgba(255,255,255,.18);color:#fff;-webkit-backdrop-filter:blur(6px);backdrop-filter:blur(6px)}
.rv-shot .plate{position:absolute;left:10px;bottom:10px;padding:2px 8px;border-radius:6px;background:#fde047;color:#111;font-size:11.5px;font-weight:800;letter-spacing:.06em}
.rv-cbody{padding:14px 16px 16px;display:flex;flex-direction:column;gap:3px;min-width:0}
.rv-cbody .nm{font-size:15px;font-weight:700;color:var(--fin-ink);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.rv-cbody .sub{font-size:12px;color:var(--fin-muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.rv-cfigs{display:flex;gap:18px;margin:10px 0 8px}
.rv-cfigs small{display:block;font-size:10.5px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;color:var(--fin-muted)}
.rv-cfigs b{font-size:15px;color:var(--fin-ink);font-variant-numeric:tabular-nums;white-space:nowrap}
.rv-cfigs b.late{color:var(--fin-critical)}
.rv-cmeta{display:flex;gap:12px;flex-wrap:wrap;margin-top:8px;padding-top:9px;border-top:1px solid var(--fin-ring);font-size:11.5px;color:var(--fin-muted)}

/* Picking a book */
.rv-years{display:grid;grid-template-columns:repeat(auto-fill,minmax(190px,1fr));gap:12px}
.rv-year{display:flex;flex-direction:column;gap:3px;padding:16px;border-radius:14px;text-decoration:none !important;background:var(--fin-surface,#fff);
    border:1.5px solid var(--fin-ring,#dbe5f4);color:var(--fin-ink,#101828) !important;transition:border-color .2s,box-shadow .2s,transform .2s}
.rv-year:hover{border-color:#2563eb;box-shadow:0 10px 24px -14px rgba(37,99,235,.7);transform:translateY(-2px)}
.rv-year.on{border-color:#2563eb;box-shadow:0 0 0 3px rgba(37,99,235,.2)}
.rv-year .y{font-size:24px;font-weight:800;letter-spacing:-.02em}
.rv-year .n{font-size:12px;color:var(--fin-muted,#667085)}
.rv-year b{margin-top:6px;font-size:15px;color:#2563eb;font-variant-numeric:tabular-nums}
[data-theme="dark"] .rv-year{background:#16233d;border-color:#293e66;color:#e6edf7 !important}
[data-theme="dark"] .rv-year b{color:#7fb0ff}
.rv-year.all .y{font-size:20px}

@media (max-width:1199.98px){.rv-kpis{grid-template-columns:repeat(3,minmax(0,1fr))}.rv-kpi:nth-child(4){border-left:0}.rv-kpi:nth-child(n+4){border-top:1px solid rgba(255,255,255,.08)}}
@media (max-width:767.98px){.rv-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.rv-kpi{border-left:0 !important;border-top:1px solid rgba(255,255,255,.08)}.rv-top{padding:18px}.rv-age{padding:12px 18px 16px}.rv-search input{min-width:0}}
</style>

<div class="fin rv">

<?php if ($needsYearPick): ?>
    <section class="rv-hero">
        <div class="rv-top">
            <div>
                <div class="rv-kick"><i class="fa fa-file-invoice-dollar"></i>Receivables</div>
                <div class="rv-big">Which book?</div>
                <div class="rv-sub">Pick the year the credit was issued, or open every account at once.</div>
            </div>
            <div class="rv-acts">
                <?php if (creditCanRecord()): ?><a class="rv-btn" href="<?= BASE_URL ?>/modules/finance/receivables_import.php"><i class="fa fa-file-excel"></i>Import from Excel</a><?php endif; ?>
                <a class="rv-btn" href="<?= BASE_URL ?>/modules/finance/index.php"><i class="fa fa-scale-balanced"></i>Dashboard</a>
            </div>
        </div>
    </section>
    <div class="rv-years">
        <?php foreach ($yearSummary as $ys): $yNum = (int)$ys['year']; ?>
        <a class="rv-year" href="<?= e($rbUrl(['year' => (string)$yNum])) ?>">
            <span class="y"><?= $yNum ?></span>
            <span class="n"><?= (int)$ys['running'] ?> account<?= (int)$ys['running'] === 1 ? '' : 's' ?> not cleared</span>
            <b>KES <?= e(finShort((float)$ys['outstanding'])) ?> outstanding</b>
        </a>
        <?php endforeach; ?>
        <a class="rv-year all" href="<?= e($rbUrl(['year' => 'all'])) ?>">
            <span class="y"><i class="fa fa-layer-group me-1"></i>All years</span>
            <span class="n">Every account, cleared ones too</span>
            <b>Open the whole book</b>
        </a>
    </div>
    <?php if (!$yearSummary): ?>
    <div class="fin-note mt-3"><i class="fa fa-circle-check" style="color:var(--fin-good)"></i><div>Every credit account issued so far has been cleared.</div></div>
    <?php endif; ?>

<?php else:
    $bookName = $yearFilter > 0 ? 'Credits issued in ' . $yearFilter : 'Every year';
    $ageTotal = array_sum($aging) ?: 1;
    $overPct  = $totals['outstanding'] > 0 ? (int)round($totals['overdue'] / $totals['outstanding'] * 100) : 0;
    $ageLbl   = ['0' => 'Not yet due', '30' => '1–30 days', '60' => '31–60 days', '90' => '61–90 days', '91' => 'Over 90 days'];
?>
    <section class="rv-hero">
        <div class="rv-top">
            <div>
                <div class="rv-kick"><i class="fa fa-file-invoice-dollar"></i>Receivables · <?= e($bookName) ?></div>
                <div class="rv-big"><small>KES</small><span class="tnum"><?= e(number_format($totals['outstanding'])) ?></span></div>
                <div class="rv-sub">Outstanding on <?= (int)$totals['accounts'] ?> open account<?= $totals['accounts'] === 1 ? '' : 's' ?> · as at <?= e($now) ?></div>
            </div>
            <div class="rv-acts">
                <button type="button" class="rv-btn pri" data-bs-toggle="modal" data-bs-target="#rbYearModal"><i class="fa fa-calendar-days"></i><?= $yearFilter > 0 ? 'Year ' . (int)$yearFilter : 'All years' ?></button>
                <?php if (creditCanRecord()): ?><a class="rv-btn" href="<?= BASE_URL ?>/modules/finance/receivables_import.php"><i class="fa fa-file-excel"></i>Import</a><?php endif; ?>
                <a class="rv-btn" href="<?= BASE_URL ?>/modules/finance/month.php"><i class="fa fa-calendar-check"></i>Monthly collection</a>
                <a class="rv-btn" href="<?= BASE_URL ?>/modules/finance/index.php"><i class="fa fa-scale-balanced"></i>Dashboard</a>
                <?php if (hasRole('finance_manager')): ?><a class="rv-btn" href="<?= BASE_URL ?>/modules/finance/settings.php" title="Reminders and notifications"><i class="fa fa-bell"></i></a><?php endif; ?>
            </div>
        </div>
        <div class="rv-kpis">
            <div class="rv-kpi <?= $totals['overdue'] > 0.5 ? 'bad' : 'good' ?>">
                <small><i class="fa fa-triangle-exclamation"></i>Overdue</small>
                <b>KES <?= e(finShort($totals['overdue'])) ?></b>
                <span><?= (int)$totals['overdue_accounts'] ?> account<?= $totals['overdue_accounts'] === 1 ? '' : 's' ?> · <?= $overPct ?>% of the book</span>
            </div>
            <div class="rv-kpi">
                <small><i class="fa fa-clock"></i>Due in 7 days</small>
                <b>KES <?= e(finShort($due7)) ?></b>
                <span><?= $due7n ?> instalment<?= $due7n === 1 ? '' : 's' ?></span>
            </div>
            <div class="rv-kpi good">
                <small><i class="fa fa-sack-dollar"></i>Collected this month</small>
                <b>KES <?= e(finShort($collected)) ?></b>
                <span><?= $collectedN ?> payment<?= $collectedN === 1 ? '' : 's' ?></span>
            </div>
            <div class="rv-kpi">
                <small><i class="fa fa-gavel"></i>With lawyers</small>
                <b>KES <?= e(finShort($totals['legal'])) ?></b>
                <span><?= (int)$totals['legal_accounts'] ?> case<?= $totals['legal_accounts'] === 1 ? '' : 's' ?></span>
            </div>
            <div class="rv-kpi">
                <small><i class="fa fa-circle-check"></i>Cleared</small>
                <b><?= (int)$totals['cleared'] ?></b>
                <span>paid off in full</span>
            </div>
        </div>
        <?php if (array_sum($aging) > 0.5): ?>
        <div class="rv-age">
            <div class="rv-age-h"><span>How old the money is</span><span>KES <?= e(finShort(array_sum($aging))) ?> unpaid</span></div>
            <div class="rv-bar" role="img" aria-label="Unpaid instalments by age">
                <?php foreach ($aging as $kk => $v): if ($v <= 0.5) continue; ?>
                <i class="ag<?= $kk ?>" style="flex:<?= max(0.8, round($v / $ageTotal * 100, 2)) ?>" title="<?= e($ageLbl[$kk]) ?>: KES <?= e(number_format($v)) ?>"></i>
                <?php endforeach; ?>
            </div>
            <div class="rv-legend">
                <?php foreach ($aging as $kk => $v): ?>
                <span><i class="ag<?= $kk ?>"></i><?= e($ageLbl[$kk]) ?> <b>KES <?= e(finShort($v)) ?></b></span>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>
    </section>

    <?php if (!$cfg['enabled']): ?>
    <div class="fin-note warning mb-3">
        <i class="fa fa-bell-slash"></i>
        <div><strong>Automatic reminders are switched off.</strong> Nobody is being reminded before a payment falls due, or chased after it.
            You can still send one by hand from an account.
            <?php if (hasRole('finance_manager')): ?><a href="<?= BASE_URL ?>/modules/finance/settings.php">Switch them on</a>.<?php endif; ?></div>
    </div>
    <?php endif; ?>

    <div class="rv-tools">
        <div class="rv-chips">
            <?php foreach ($standings as $k => $lbl): ?>
            <a class="rv-chip <?= $f['standing'] === $k ? 'on' : '' ?> <?= in_array($k, ['overdue', 'legal'], true) && !empty($counts[$k]) ? 'hot' : '' ?>" href="<?= e($rbUrl(['standing' => $k])) ?>">
                <?= e($lbl) ?><span class="n"><?= $k === '' ? count($all) : (int)($counts[$k] ?? 0) ?></span>
            </a>
            <?php endforeach; ?>
        </div>
        <form method="get" class="rv-find">
            <?php if ($yearRaw !== ''): ?><input type="hidden" name="year" value="<?= e($yearRaw) ?>"><?php endif; ?>
            <?php if ($f['standing'] !== ''): ?><input type="hidden" name="standing" value="<?= e($f['standing']) ?>"><?php endif; ?>
            <?php if ($view !== 'list'): ?><input type="hidden" name="view" value="<?= e($view) ?>"><?php endif; ?>
            <div class="rv-search"><i class="fa fa-magnifying-glass"></i>
                <input type="search" name="q" class="form-control" value="<?= e($f['q']) ?>" placeholder="Buyer, car, registration or reference" autocomplete="off"></div>
            <?php if ($managers): ?>
            <select name="manager" class="form-select" style="width:auto" onchange="this.form.submit()" aria-label="Account manager">
                <option value="">Any manager</option>
                <?php foreach ($managers as $m): ?>
                <option value="<?= (int)$m['id'] ?>" <?= $f['manager'] === (int)$m['id'] ? 'selected' : '' ?>><?= e((string)$m['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php endif; ?>
            <select name="sort" class="form-select" style="width:auto" onchange="this.form.submit()" aria-label="Sort">
                <?php foreach ($sorts as $k => $lbl): ?>
                <option value="<?= e($k) ?>" <?= $sort === $k ? 'selected' : '' ?>><?= e($lbl) ?></option>
                <?php endforeach; ?>
            </select>
            <div class="rv-seg" role="group" aria-label="View">
                <a href="<?= e($rbUrl(['view' => ''])) ?>" class="<?= $view === 'list' ? 'on' : '' ?>"><i class="fa fa-list"></i>List</a>
                <a href="<?= e($rbUrl(['view' => 'cards'])) ?>" class="<?= $view === 'cards' ? 'on' : '' ?>"><i class="fa fa-grip"></i>Cards</a>
            </div>
            <a class="rv-ico-btn" href="<?= e($rbUrl(['format' => 'csv'])) ?>" title="Download this list as a spreadsheet"><i class="fa fa-file-excel"></i></a>
            <?php if ($f['q'] !== '' || $f['manager']): ?><a class="rv-ico-btn" href="<?= e($rbUrl(['q' => '', 'manager' => ''])) ?>" title="Clear the search"><i class="fa fa-xmark"></i></a><?php endif; ?>
        </form>
    </div>

    <?php if (!$book): ?>
    <div class="fin-card"><div class="fin-body text-center py-5">
        <i class="fa fa-folder-open fa-2x mb-2" style="color:var(--fin-axis)"></i>
        <p class="fin-empty mb-2"><?= count($all) ? 'No account matches that.' : 'No car has been sold on credit in this book. A credit agreement is created from a lead once it is reserved.' ?></p>
        <?php if (count($all)): ?><a class="btn btn-outline-secondary btn-sm" href="<?= e($rbUrl(['standing' => '', 'q' => '', 'manager' => ''])) ?>">Show every account</a><?php endif; ?>
    </div></div>

    <?php else:
        $waLink = static function (string $phone): string {
            $d = preg_replace('/\D+/', '', $phone);
            if (str_starts_with($d, '0')) $d = '254' . substr($d, 1);
            if (strlen($d) < 9) return '';
            return canAccess('whatsapp') ? BASE_URL . '/modules/whatsapp/index.php?phone=' . urlencode($d) : 'https://wa.me/' . $d;
        };
        $icon = static fn(string $tone): string => match ($tone) {
            'good' => 'fa-circle-check', 'critical' => 'fa-triangle-exclamation', 'warning' => 'fa-clock', 'legal' => 'fa-gavel', default => 'fa-circle',
        };
        $sumBal = array_sum(array_map(static fn($r) => (float)$r['balance'], $book));
        $sumOver = array_sum(array_map(static fn($r) => (float)$r['overdue_amount'], $book));
    ?>

    <?php if ($view === 'list'): ?>
    <div class="rv-list">
        <div class="rv-row head">
            <span></span><span>Buyer &amp; car</span><span>Manager</span><span>Repaid</span><span>Next due</span><span class="r">Outstanding</span><span>Standing</span><span></span>
        </div>
        <?php foreach ($book as $r):
            $st    = $r['standing'];
            $photo = trim((string)($r['car_photo'] ?? ''));
            $over  = (float)($r['overdue_amount'] ?? 0);
            $late  = $over > 0.009;
            $due   = (float)($r['due_total'] ?? 0);
            $pct   = $due > 0 ? (int)min(100, round((float)$r['paid_total'] / $due * 100)) : 0;
            $href  = BASE_URL . '/modules/finance/account.php?id=' . (int)$r['id'];
            $wa    = $waLink((string)($r['phone'] ?? ''));
            $days  = !empty($r['oldest_overdue']) ? max(0, (int)round(($todayTs - strtotime((string)$r['oldest_overdue'])) / 86400)) : 0;
        ?>
        <div class="rv-row <?= e($st['tone']) ?>">
            <div class="rv-ph"><?php if ($photo !== ''): ?><img src="<?= e(thumbUrl('cars', $photo)) ?>" alt="" loading="lazy" decoding="async"><?php else: ?><i class="fa fa-car-side"></i><?php endif; ?></div>
            <div class="rv-who">
                <a href="<?= e($href) ?>"><?= e((string)($r['buyer'] ?? 'Unnamed')) ?></a>
                <span><?= $r['car'] !== '' ? e($r['car']) : 'Vehicle not recorded' ?><?= !empty($r['registration_number']) ? ' · ' . e((string)$r['registration_number']) : '' ?><?= !empty($r['reference']) ? ' · ' . e((string)$r['reference']) : '' ?></span>
            </div>
            <div class="rv-mgr"><?= !empty($r['manager_name']) ? '<i class="fa fa-user me-1" style="opacity:.6"></i>' . e((string)$r['manager_name']) : '<span style="color:var(--fin-muted)">No manager</span>' ?></div>
            <div class="rv-prog">
                <small><span><b><?= $pct ?>%</b> repaid</span><span class="tnum"><?= e(finShort((float)$r['paid_total'])) ?> / <?= e(finShort($due)) ?></span></small>
                <div class="rv-track"><i style="width:<?= $pct ?>%"></i></div>
            </div>
            <div class="rv-when <?= $late ? 'late' : '' ?>">
                <?php if ($st['key'] === 'cleared'): ?>
                <b>Cleared</b><span><?= !empty($r['last_paid_on']) ? 'last paid ' . e(fmtDate((string)$r['last_paid_on'], 'j M Y')) : '' ?></span>
                <?php elseif ($late): ?>
                <b><?= $days ?> day<?= $days === 1 ? '' : 's' ?> late</b><span>since <?= e(fmtDate((string)$r['oldest_overdue'], 'j M Y')) ?></span>
                <?php elseif (!empty($r['next_due'])): ?>
                <b><?= e(fmtDate((string)$r['next_due'], 'j M Y')) ?></b><span><?= $r['next_amount'] !== null ? e(money((float)$r['next_amount'])) : '' ?></span>
                <?php else: ?>
                <b>—</b>
                <?php endif; ?>
            </div>
            <div class="rv-money r">
                <b><?= e(money((float)$r['balance'])) ?></b>
                <?php if ($late): ?><span><?= e(money($over)) ?> overdue</span><?php elseif (!empty($r['last_paid_on'])): ?><span style="color:var(--fin-muted);font-weight:500">paid <?= e(fmtDate((string)$r['last_paid_on'], 'j M')) ?></span><?php endif; ?>
            </div>
            <div class="rv-st"><span class="rv-pill <?= e($st['tone']) ?>"><i class="fa <?= $icon($st['tone']) ?>"></i><?= e($st['label']) ?></span></div>
            <div class="rv-do">
                <?php if ($wa !== ''): ?><a class="wa" href="<?= e($wa) ?>" target="_blank" rel="noopener" title="WhatsApp"><i class="fab fa-whatsapp"></i></a><?php endif; ?>
                <?php if (!empty($r['phone'])): ?><a href="tel:<?= e(preg_replace('/[^\d+]/', '', (string)$r['phone'])) ?>" title="Call <?= e((string)$r['phone']) ?>"><i class="fa fa-phone"></i></a><?php endif; ?>
                <a class="go" href="<?= e($href) ?>" title="Open the account"><i class="fa fa-arrow-right"></i></a>
            </div>
        </div>
        <?php endforeach; ?>
        <div class="rv-foot">
            <span><?= count($book) ?> of <?= count($all) ?> account<?= count($all) === 1 ? '' : 's' ?> · <?= e($standings[$f['standing']] ?? 'Accounts') ?></span>
            <span>Outstanding <b>KES <?= e(number_format($sumBal)) ?></b><?= $sumOver > 0.5 ? ' · overdue <b style="color:var(--fin-critical)">KES ' . e(number_format($sumOver)) . '</b>' : '' ?></span>
        </div>
    </div>

    <?php else: ?>
    <div class="rv-cards">
        <?php foreach ($book as $r):
            $st    = $r['standing'];
            $photo = trim((string)($r['car_photo'] ?? ''));
            $over  = (float)($r['overdue_amount'] ?? 0);
            $late  = $over > 0.009;
            $due   = (float)($r['due_total'] ?? 0);
            $pct   = $due > 0 ? (int)min(100, round((float)$r['paid_total'] / $due * 100)) : 0;
            $days  = !empty($r['oldest_overdue']) ? max(0, (int)round(($todayTs - strtotime((string)$r['oldest_overdue'])) / 86400)) : 0;
        ?>
        <a class="rv-card<?= $st['key'] === 'cleared' ? ' is-done' : '' ?>" href="<?= BASE_URL ?>/modules/finance/account.php?id=<?= (int)$r['id'] ?>">
            <div class="rv-shot">
                <?php if ($photo !== ''): ?><img src="<?= e(thumbUrl('cars', $photo)) ?>" alt="<?= e($r['car'] !== '' ? $r['car'] : 'The vehicle') ?>" loading="lazy" decoding="async">
                <?php else: ?><span class="none"><i class="fa fa-car-side"></i></span><?php endif; ?>
                <span class="rv-pill"><i class="fa <?= $icon($st['tone']) ?>"></i><?= e($st['label']) ?></span>
                <?php if (!empty($r['registration_number'])): ?><span class="plate"><?= e((string)$r['registration_number']) ?></span><?php endif; ?>
            </div>
            <div class="rv-cbody">
                <div class="nm"><?= e((string)($r['buyer'] ?? 'Unnamed')) ?></div>
                <div class="sub"><?= $r['car'] !== '' ? e($r['car']) : 'Vehicle not recorded' ?><?= !empty($r['reference']) ? ' · ' . e((string)$r['reference']) : '' ?></div>
                <div class="rv-cfigs">
                    <div><small>Outstanding</small><b><?= e(money((float)$r['balance'])) ?></b></div>
                    <?php if ($late): ?><div><small>Overdue</small><b class="late"><?= e(money($over)) ?></b></div><?php endif; ?>
                </div>
                <div class="rv-prog"><small><span><b><?= $pct ?>%</b> repaid</span><span class="tnum"><?= e(finShort((float)$r['paid_total'])) ?> / <?= e(finShort($due)) ?></span></small>
                    <div class="rv-track"><i style="width:<?= $pct ?>%"></i></div></div>
                <div class="rv-cmeta">
                    <?php if ($st['key'] !== 'cleared' && $late): ?><span style="color:var(--fin-critical);font-weight:650"><i class="fa fa-calendar-xmark me-1"></i><?= $days ?> days late</span>
                    <?php elseif ($st['key'] !== 'cleared' && !empty($r['next_due'])): ?><span><i class="fa fa-calendar-day me-1"></i>due <?= e(fmtDate((string)$r['next_due'], 'j M')) ?></span><?php endif; ?>
                    <?php if (!empty($r['last_paid_on'])): ?><span><i class="fa fa-receipt me-1"></i>paid <?= e(fmtDate((string)$r['last_paid_on'], 'j M')) ?></span><?php endif; ?>
                    <?php if (!empty($r['manager_name'])): ?><span><i class="fa fa-user me-1"></i><?= e((string)$r['manager_name']) ?></span><?php endif; ?>
                    <?php if ((int)($r['note_count'] ?? 0) > 0): ?><span><i class="fa fa-note-sticky me-1"></i><?= (int)$r['note_count'] ?></span><?php endif; ?>
                </div>
            </div>
        </a>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php endif; ?>
<?php endif; ?>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
