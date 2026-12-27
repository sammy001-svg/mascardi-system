<?php
/**
 * One logbook transfer: where it has got to, what it needs next, and its story.
 *
 * Each step is moved on from here, and each records its date and anything the
 * step produces: the NTSA reference when it is lodged, the new logbook's serial
 * when it is collected, and who signed for it when it is handed over. A
 * transfer can be put on hold (and released back to the step it was on), or
 * cancelled, each with a reason. Everything lands on the timeline.
 *
 * Handing a logbook to a buyer is refused while it is held as security on a
 * credit sale still being paid (lbtCreditHold()); finance releases that on the
 * credit account when it is completed.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_bootstrap.php';
requireLogin();
canAccess('logbook_transfers') || redirect(BASE_URL . '/index.php');

$db = getDB();
lbtEnsureSchema($db);
$canEdit = canWrite('logbook_transfers');
$id      = (int)($_GET['id'] ?? 0);
$self    = BASE_URL . '/modules/logbook_transfers/view.php?id=' . $id;

$load = static function () use ($db, $id): ?array {
    $st = $db->prepare("SELECT t.*, c.make, c.model, c.year, c.color, c.registration_number, c.chassis_number,
                               u.name AS created_by_name
                          FROM logbook_transfers t
                          LEFT JOIN cars  c ON c.id = t.car_id
                          LEFT JOIN users u ON u.id = t.created_by
                         WHERE t.id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
};
$t = $load();
if (!$t) {
    setFlash('warning', 'That logbook transfer no longer exists.');
    redirect(BASE_URL . '/modules/logbook_transfers/index.php');
}

try { $today = (string)$db->query("SELECT CURDATE()")->fetchColumn(); } catch (\Throwable $_) { $today = date('Y-m-d'); }
$statuses = lbtStatuses();
$status   = (string)$t['status'];
$num      = (string)$t['transfer_number'];
$hold     = $t['direction'] !== 'to_company' ? lbtCreditHold($db, (int)$t['car_id']) : null;

/* ── Changes ──────────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $act = (string)($_POST['act'] ?? '');

    if ($act === 'delete') {
        if (!hasRole('admin') || !in_array($status, ['pending', 'cancelled'], true)) {
            setFlash('danger', 'Only an administrator can delete a transfer, and only one not yet lodged or one cancelled.');
            redirect($self);
        }
        $db->prepare("DELETE FROM logbook_transfer_events WHERE transfer_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM logbook_transfers WHERE id = ?")->execute([$id]);
        logActivity('delete', 'logbook_transfers', $id, "Deleted logbook transfer {$num}");
        setFlash('success', "Logbook transfer {$num} deleted.");
        redirect(BASE_URL . '/modules/logbook_transfers/index.php');
    }

    if (!$canEdit) {
        setFlash('danger', 'You can see logbook transfers but not change them.');
        redirect($self);
    }

    $note = trim((string)($_POST['note'] ?? ''));
    $date = (string)($_POST['date'] ?? '');
    $okDate = static fn(string $d): bool => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && $d <= $today;

    if ($act === 'note') {
        if ($note === '') { setFlash('warning', 'Write the note first.'); redirect($self); }
        lbtLog($db, $id, null, $note);
        setFlash('success', 'Note added.');
        redirect($self . '#timeline');
    }

    if (!lbtIsOpen($status)) {
        setFlash('info', "{$num} is " . strtolower($statuses[$status][0]) . '; its record is kept as it is.');
        redirect($self);
    }

    if ($act === 'docs') {
        $set = []; $vals = []; $got = []; $lost = [];
        foreach (lbtDocs() as $k => [$lbl]) {
            $v = !empty($_POST[$k]) ? 1 : 0;
            if ($v !== (int)$t[$k]) {
                if ($v) $got[] = $lbl; else $lost[] = $lbl;
            }
            $set[] = "$k = ?"; $vals[] = $v;
        }
        $db->prepare("UPDATE logbook_transfers SET " . implode(', ', $set) . " WHERE id = ?")->execute(array_merge($vals, [$id]));
        if ($got || $lost) {
            lbtLog($db, $id, null, trim(($got ? 'Received: ' . implode(', ', $got) . '. ' : '')
                                   . ($lost ? 'No longer in hand: ' . implode(', ', $lost) . '.' : '')));
        }
        setFlash('success', 'Papers updated.');
        redirect($self);
    }

    if ($act === 'advance') {
        $from = $status === 'on_hold' ? '' : $status;
        $to   = $from !== '' ? lbtNext($from) : null;
        if (!$to || ($_POST['to'] ?? '') !== $to) {
            setFlash('warning', 'This transfer has moved on since the page was opened. Here it is as it stands.');
            redirect($self);
        }
        if (!$okDate($date)) {
            setFlash('warning', 'Give the date it happened: today or earlier.');
            redirect($self);
        }
        $cols = ['status' => $to];
        $line = $statuses[$to][0] . ' on ' . date('j M Y', strtotime($date));

        if ($to === 'submitted') {
            $ref = trim((string)($_POST['ntsa_reference'] ?? ''));
            if ($ref === '') { setFlash('warning', 'Give the NTSA reference the transfer was lodged under.'); redirect($self); }
            $cols += ['submitted_on' => $date, 'ntsa_reference' => mb_substr($ref, 0, 80)];
            $fee = trim(str_replace([',', ' '], '', (string)($_POST['fee'] ?? '')));
            if ($fee !== '' && is_numeric($fee) && (float)$fee >= 0) $cols['fee'] = round((float)$fee, 2);
            $missing = count(lbtDocs()) - lbtDocCount($t);
            $line .= ' · reference ' . $ref . ($missing ? " · lodged with {$missing} paper" . ($missing === 1 ? '' : 's') . ' still to come' : '');
        } elseif ($to === 'approved') {
            $cols['approved_on'] = $date;
        } elseif ($to === 'collected') {
            $serial = trim((string)($_POST['new_logbook_serial'] ?? ''));
            $cols += ['collected_on' => $date, 'new_logbook_serial' => $serial !== '' ? mb_substr($serial, 0, 60) : null];
            if ($serial !== '') $line .= ' · new logbook ' . $serial;
        } elseif ($to === 'handed_over') {
            if ($hold) {
                setFlash('danger', 'The logbook is held as security on credit account ' . ($hold['reference'] ?: '#' . $hold['id'])
                    . '. It is handed over once that account is completed and finance releases it.');
                redirect($self);
            }
            $who  = trim((string)($_POST['handed_to_name'] ?? ''));
            $whoId = trim((string)($_POST['handed_to_id'] ?? ''));
            if ($who === '') { setFlash('warning', 'Say who signed for the logbook.'); redirect($self); }
            $cols += ['handed_over_on' => $date, 'handed_to_name' => mb_substr($who, 0, 150), 'handed_to_id' => $whoId !== '' ? mb_substr($whoId, 0, 50) : null];
            $line .= ' · signed for by ' . $who . ($whoId !== '' ? ' (ID ' . $whoId . ')' : '');
        }

        $set = implode(', ', array_map(static fn($c) => "$c = ?", array_keys($cols)));
        // Guarded on the step it was on, so two people moving it at once move it once.
        $st = $db->prepare("UPDATE logbook_transfers SET $set WHERE id = ? AND status = ?");
        $st->execute(array_merge(array_values($cols), [$id, $status]));
        if ($st->rowCount() === 0) {
            setFlash('warning', 'Somebody else moved this transfer on a moment ago. Here it is as it stands.');
            redirect($self);
        }
        lbtLog($db, $id, $to, $line . ($note !== '' ? ' · ' . $note : ''));
        logActivity('update', 'logbook_transfers', $id, "{$num}: {$statuses[$to][0]}");
        setFlash('success', "{$num}: " . strtolower($statuses[$to][0]) . '.'
            . ($to === 'handed_over' ? ' The transfer is complete.' : ''));
        redirect($self);
    }

    if ($act === 'hold') {
        if ($status === 'on_hold') redirect($self);
        if ($note === '') { setFlash('warning', 'Say why it is on hold, so whoever picks it up knows what it waits for.'); redirect($self); }
        $db->prepare("UPDATE logbook_transfers SET status = 'on_hold', held_from = ?, hold_reason = ? WHERE id = ?")
           ->execute([$status, mb_substr($note, 0, 255), $id]);
        lbtLog($db, $id, 'on_hold', 'Put on hold: ' . $note);
        setFlash('success', "{$num} is on hold.");
        redirect($self);
    }

    if ($act === 'release') {
        if ($status !== 'on_hold') redirect($self);
        $back = in_array((string)$t['held_from'], lbtSteps(), true) ? (string)$t['held_from'] : 'pending';
        $db->prepare("UPDATE logbook_transfers SET status = ?, held_from = NULL, hold_reason = NULL WHERE id = ?")->execute([$back, $id]);
        lbtLog($db, $id, $back, 'Taken off hold, back to ' . strtolower($statuses[$back][0]) . ($note !== '' ? ' · ' . $note : ''));
        setFlash('success', "{$num} is off hold.");
        redirect($self);
    }

    if ($act === 'cancel') {
        if ($note === '') { setFlash('warning', 'Say why it is cancelled.'); redirect($self); }
        $db->prepare("UPDATE logbook_transfers SET status = 'cancelled', hold_reason = ? WHERE id = ?")->execute([mb_substr($note, 0, 255), $id]);
        lbtLog($db, $id, 'cancelled', 'Cancelled: ' . $note);
        logActivity('update', 'logbook_transfers', $id, "{$num}: cancelled");
        setFlash('success', "{$num} cancelled.");
        redirect($self);
    }

    redirect($self);
}

/* ── For the page ─────────────────────────────────────────────────────────── */
$events = [];
try {
    $st = $db->prepare("SELECT e.*, u.name AS user_name FROM logbook_transfer_events e
                          LEFT JOIN users u ON u.id = e.user_id
                         WHERE e.transfer_id = ? ORDER BY e.id DESC");
    $st->execute([$id]);
    $events = $st->fetchAll(PDO::FETCH_ASSOC);
} catch (\Throwable $_) {}

[$stLabel, $stIcon, $stTone] = $statuses[$status] ?? [ucfirst($status), 'fa-circle', 'cancelled'];
$dirs     = lbtDirections();
[$dirLong, $dirShort, $dirIcon] = $dirs[$t['direction']] ?? $dirs['to_buyer'];
$docs     = lbtDocs();
$docN     = lbtDocCount($t);
$open     = lbtIsOpen($status);
$stepAt   = $status === 'on_hold' ? (string)$t['held_from'] : $status;
$next     = $status === 'on_hold' || !$open ? null : lbtNext($status);
$stepDate = [
    'pending'     => substr((string)$t['created_at'], 0, 10),
    'submitted'   => $t['submitted_on'],
    'approved'    => $t['approved_on'],
    'collected'   => $t['collected_on'],
    'handed_over' => $t['handed_over_on'],
];
$carName  = lbtCarLabel($t, false) ?: 'Car #' . (int)$t['car_id'];
$plate    = trim((string)$t['registration_number']) !== '' ? strtoupper((string)$t['registration_number']) : '';
$money    = static fn($v): string => $v === null || $v === '' ? '' : 'KES ' . number_format((float)$v);
$payers   = lbtPayers();
$ageDays  = 0;
try {
    $st = $db->prepare("SELECT DATEDIFF(CURDATE(), DATE(created_at)) FROM logbook_transfers WHERE id = ?");
    $st->execute([$id]);
    $ageDays = (int)$st->fetchColumn();
} catch (\Throwable $_) {}

$nextCopy = [
    'submitted'   => ['Lodge it with NTSA', 'fa-paper-plane', 'Once the transfer is lodged on the NTSA portal, record the date and the reference it was given.'],
    'approved'    => ['Mark it approved', 'fa-stamp', 'NTSA has approved the transfer and the new logbook is being printed.'],
    'collected'   => ['Record the new logbook', 'fa-book', 'The new logbook, in the new name, has been collected from NTSA.'],
    'handed_over' => ['Hand it over', 'fa-handshake', 'The new logbook has been given to its owner. Record who signed for it.'],
];

$pageTitle  = $num . ' · Logbook Transfer';
$pageStyles = ['leads.css', 'logbook.css'];
include __DIR__ . '/../../includes/header.php';
?>
<div class="ld">

<header class="lb-head">
    <div>
        <a href="index.php" class="small text-decoration-none"><i class="fa fa-arrow-left me-1"></i>Logbook transfers</a>
        <h1 class="mt-1">
            <?= e($num) ?>
            <span class="ld-chip s-<?= e($stTone) ?>"><i class="fa <?= e($stIcon) ?>"></i><?= e($stLabel) ?></span>
        </h1>
        <p>
            <b><?= e($carName) ?></b><?= $plate !== '' ? ' · ' . e($plate) : '' ?>
            · <i class="fa <?= e($dirIcon) ?> mx-1"></i><?= e($dirShort) ?>
            · opened <?= e(fmtDate($t['created_at'], 'j M Y')) ?><?= $t['created_by_name'] ? ' by ' . e($t['created_by_name']) : '' ?>
            <?php if ($open): ?>· <?= $ageDays ?> day<?= $ageDays === 1 ? '' : 's' ?> so far<?php endif; ?>
        </p>
    </div>
    <div class="ld-actions">
        <a href="<?= BASE_URL ?>/modules/cars/view.php?id=<?= (int)$t['car_id'] ?>" class="ld-btn"><i class="fa fa-car-side"></i>The car</a>
        <?php if ($open && $canEdit): ?>
        <a href="edit.php?id=<?= $id ?>" class="ld-btn"><i class="fa fa-pen"></i>Edit details</a>
        <?php endif; ?>
        <?php if (hasRole('admin') && in_array($status, ['pending', 'cancelled'], true)): ?>
        <form method="POST" class="d-inline" onsubmit="return confirm('Delete <?= e($num) ?> and its timeline? This cannot be undone.')">
            <input type="hidden" name="act" value="delete">
            <button type="submit" class="ld-btn"><i class="fa fa-trash text-danger"></i>Delete</button>
        </form>
        <?php endif; ?>
    </div>
</header>

<!-- ── Where it has got to ──────────────────────────────────────────────── -->
<section class="lb-card mb-3">
    <div class="lb-rail<?= $status === 'on_hold' || $status === 'cancelled' ? ' off' : '' ?>">
        <?php $reached = true; foreach (lbtSteps() as $s):
            [$sl, $si] = $statuses[$s];
            $isNow  = $s === $stepAt && $status !== 'cancelled' && $status !== 'handed_over';
            $isDone = $status === 'handed_over' || (!$isNow && $reached && $s !== $stepAt && !empty($stepDate[$s]));
            if ($s === $stepAt) $reached = false;
            $cls = $isNow ? 'now' : ($isDone ? 'done' : '');
        ?>
        <div class="lb-step <?= $cls ?>">
            <span class="dot"><i class="fa <?= $isDone ? 'fa-check' : e($si) ?>"></i></span>
            <b><?= e($sl) ?></b>
            <small><?= !empty($stepDate[$s]) && ($isDone || $isNow) ? e(fmtDate($stepDate[$s], 'j M Y')) : '' ?></small>
        </div>
        <?php endforeach; ?>
    </div>
</section>

<?php if ($status === 'on_hold'): ?>
<div class="lb-hold mb-3"><i class="fa fa-hand"></i><div><b>On hold.</b> <?= e((string)$t['hold_reason']) ?></div></div>
<?php elseif ($status === 'cancelled'): ?>
<div class="lb-hold mb-3"><i class="fa fa-ban"></i><div><b>Cancelled.</b> <?= e((string)$t['hold_reason']) ?></div></div>
<?php endif; ?>
<?php if ($hold && $status !== 'handed_over' && $status !== 'cancelled'): ?>
<div class="lb-hold mb-3">
    <i class="fa fa-lock"></i>
    <div>
        <b>The logbook is held as security on credit account <?= e($hold['reference'] ?: '#' . $hold['id']) ?>.</b>
        The transfer can go ahead at NTSA, but the new logbook stays with us until the account is completed and finance releases it.
        <a href="<?= BASE_URL ?>/modules/finance/account.php?id=<?= (int)$hold['id'] ?>">Open the account</a>
    </div>
</div>
<?php endif; ?>

<div class="lb-grid">
<div class="lb-col">

    <!-- ── What it needs next ───────────────────────────────────────────── -->
    <?php if ($open && $canEdit): ?>
    <section class="lb-card lb-next">
        <?php if ($status === 'on_hold'): ?>
        <div class="lb-card-h"><span class="ic"><i class="fa fa-play"></i></span>Take it off hold</div>
        <form method="POST" class="lb-card-b">
            <input type="hidden" name="act" value="release">
            <p class="lb-next-lead">It goes back to <b><?= e(strtolower($statuses[in_array((string)$t['held_from'], lbtSteps(), true) ? (string)$t['held_from'] : 'pending'][0])) ?></b>, where it was.</p>
            <input type="text" name="note" class="form-control mb-2" maxlength="300" placeholder="What changed (optional)">
            <button class="btn btn-primary"><i class="fa fa-play me-1"></i>Take off hold</button>
        </form>
        <?php elseif ($next): [$nt, $ni, $nd] = $nextCopy[$next]; ?>
        <div class="lb-card-h"><span class="ic"><i class="fa <?= e($ni) ?>"></i></span>Next: <?= e($nt) ?></div>
        <form method="POST" class="lb-card-b">
            <input type="hidden" name="act" value="advance">
            <input type="hidden" name="to" value="<?= e($next) ?>">
            <p class="lb-next-lead"><?= e($nd) ?></p>
            <?php if ($next === 'submitted' && $docN < count($docs)): ?>
            <ul class="lb-missing" aria-label="Papers still to come">
                <?php foreach ($docs as $k => [$lbl]): if ((int)$t[$k]) continue; ?>
                <li><i class="fa fa-hourglass-half me-1"></i><?= e($lbl) ?></li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
            <?php if ($next === 'handed_over' && $hold): ?>
            <p class="text-danger small fw-semibold mb-2"><i class="fa fa-lock me-1"></i>Held for the credit account: it cannot be handed over yet.</p>
            <?php endif; ?>
            <div class="row g-2">
                <div class="col-sm-5">
                    <label class="form-label small fw-semibold" for="lbDate">Date</label>
                    <input type="date" name="date" id="lbDate" class="form-control" value="<?= e($today) ?>" max="<?= e($today) ?>" required>
                </div>
                <?php if ($next === 'submitted'): ?>
                <div class="col-sm-7">
                    <label class="form-label small fw-semibold" for="lbNtsa">NTSA reference</label>
                    <input type="text" name="ntsa_reference" id="lbNtsa" class="form-control" maxlength="80" required value="<?= e((string)$t['ntsa_reference']) ?>">
                </div>
                <div class="col-sm-5">
                    <label class="form-label small fw-semibold" for="lbFee2">Fee paid (KES)</label>
                    <input type="text" name="fee" id="lbFee2" inputmode="decimal" class="form-control"
                           value="<?= $t['fee'] !== null ? e(rtrim(rtrim(number_format((float)$t['fee'], 2, '.', ''), '0'), '.')) : '' ?>">
                </div>
                <?php elseif ($next === 'collected'): ?>
                <div class="col-sm-7">
                    <label class="form-label small fw-semibold" for="lbNew">New logbook serial</label>
                    <input type="text" name="new_logbook_serial" id="lbNew" class="form-control" maxlength="60">
                </div>
                <?php elseif ($next === 'handed_over'): ?>
                <div class="col-sm-7">
                    <label class="form-label small fw-semibold" for="lbWho">Signed for by</label>
                    <input type="text" name="handed_to_name" id="lbWho" class="form-control" maxlength="150" required value="<?= e((string)$t['to_name']) ?>">
                </div>
                <div class="col-sm-5">
                    <label class="form-label small fw-semibold" for="lbWhoId">Their ID number</label>
                    <input type="text" name="handed_to_id" id="lbWhoId" class="form-control" maxlength="50" value="<?= e((string)$t['to_id_number']) ?>">
                </div>
                <?php endif; ?>
                <div class="col-12">
                    <input type="text" name="note" class="form-control" maxlength="300" placeholder="A note for the timeline (optional)">
                </div>
            </div>
            <div class="d-flex gap-2 flex-wrap mt-3">
                <button class="btn btn-primary" <?= $next === 'handed_over' && $hold ? 'disabled' : '' ?>>
                    <i class="fa <?= e($ni) ?> me-1"></i><?= e($nt) ?>
                </button>
                <button type="button" class="btn btn-light" data-bs-toggle="collapse" data-bs-target="#lbOff" aria-expanded="false">
                    Hold or cancel…
                </button>
            </div>
        </form>
        <div class="collapse" id="lbOff">
            <div class="lb-card-b pt-0">
                <form method="POST" class="d-flex gap-2 flex-wrap">
                    <input type="text" name="note" class="form-control flex-grow-1" style="min-width:200px" maxlength="255" required
                           placeholder="The reason: what it waits for, or why it stops">
                    <button class="btn btn-outline-warning" name="act" value="hold"><i class="fa fa-hand me-1"></i>Put on hold</button>
                    <button class="btn btn-outline-danger" name="act" value="cancel"
                            onclick="return confirm('Cancel <?= e($num) ?>? It stays on record as cancelled.')"><i class="fa fa-ban me-1"></i>Cancel it</button>
                </form>
            </div>
        </div>
        <?php endif; ?>
    </section>
    <?php elseif ($status === 'handed_over'): ?>
    <section class="lb-card">
        <div class="lb-card-b lb-done-note">
            <i class="fa fa-circle-check"></i>
            <div>
                <b>Complete.</b> The new logbook was handed over on <?= e(fmtDate($t['handed_over_on'], 'j M Y')) ?>
                <?= $t['handed_to_name'] ? ' to ' . e($t['handed_to_name']) . ($t['handed_to_id'] ? ' (ID ' . e($t['handed_to_id']) . ')' : '') : '' ?>.
            </div>
        </div>
    </section>
    <?php endif; ?>

    <!-- ── The two names ────────────────────────────────────────────────── -->
    <section class="lb-card">
        <div class="lb-card-h"><span class="ic"><i class="fa fa-people-arrows"></i></span>Ownership
            <span class="aside"><?= e($dirLong) ?></span>
        </div>
        <div class="lb-card-b lb-sides">
            <?php foreach (['from' => 'In the name of now', 'to' => 'Going into the name of'] as $side => $title): ?>
            <?php if ($side === 'to'): ?><div class="lb-arrow" aria-hidden="true"><i class="fa fa-arrow-right"></i></div><?php endif; ?>
            <div class="lb-side">
                <h4><?= e($title) ?></h4>
                <div class="nm"><?= e((string)$t[$side . '_name']) ?></div>
                <dl class="lb-kv">
                    <dt>ID / reg. no.</dt><dd class="<?= $t[$side . '_id_number'] ? '' : 'muted' ?>"><?= e((string)($t[$side . '_id_number'] ?: 'Not given')) ?></dd>
                    <dt>KRA PIN</dt><dd class="<?= $t[$side . '_kra_pin'] ? '' : 'muted' ?>"><?= e((string)($t[$side . '_kra_pin'] ?: 'Not given')) ?></dd>
                    <dt>Phone</dt>
                    <dd class="<?= $t[$side . '_phone'] ? '' : 'muted' ?>">
                        <?php if ($t[$side . '_phone']): ?>
                        <a href="tel:<?= e(preg_replace('/[^\d+]/', '', (string)$t[$side . '_phone'])) ?>"><?= e((string)$t[$side . '_phone']) ?></a>
                        <?php else: ?>Not given<?php endif; ?>
                    </dd>
                </dl>
            </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- ── The papers ───────────────────────────────────────────────────── -->
    <section class="lb-card">
        <div class="lb-card-h"><span class="ic"><i class="fa fa-folder-open"></i></span>Papers in hand
            <span class="aside"><?= $docN ?> of <?= count($docs) ?></span>
        </div>
        <form method="POST" class="lb-card-b">
            <input type="hidden" name="act" value="docs">
            <div class="lb-papers">
                <?php foreach ($docs as $k => [$lbl, $icon]): ?>
                <label class="lb-paper">
                    <input type="checkbox" name="<?= e($k) ?>" value="1" <?= (int)$t[$k] ? 'checked' : '' ?> <?= $open && $canEdit ? '' : 'disabled' ?>>
                    <span><span class="box"><i class="fa fa-check"></i></span><i class="fa <?= e($icon) ?>"></i><?= e($lbl) ?></span>
                </label>
                <?php endforeach; ?>
            </div>
            <?php if ($open && $canEdit): ?>
            <div class="mt-3"><button class="btn btn-outline-primary btn-sm"><i class="fa fa-check me-1"></i>Save the papers</button></div>
            <?php endif; ?>
        </form>
    </section>
</div>

<div class="lb-col">
    <!-- ── The particulars ──────────────────────────────────────────────── -->
    <section class="lb-card">
        <div class="lb-card-h"><span class="ic"><i class="fa fa-book"></i></span>Logbook and NTSA</div>
        <div class="lb-card-b">
            <dl class="lb-kv">
                <dt>Car</dt><dd><?= e($carName) ?><?= $t['color'] ? ', ' . e(strtolower((string)$t['color'])) : '' ?></dd>
                <dt>Plate</dt><dd class="<?= $plate !== '' ? '' : 'muted' ?>"><?= $plate !== '' ? '<span class="lb-plate">' . e($plate) . '</span>' : 'Unregistered' ?></dd>
                <?php if ($t['chassis_number']): ?><dt>Chassis</dt><dd><?= e((string)$t['chassis_number']) ?></dd><?php endif; ?>
                <dt>Logbook serial</dt><dd class="<?= $t['logbook_serial'] ? '' : 'muted' ?>"><?= e((string)($t['logbook_serial'] ?: 'Not recorded')) ?></dd>
                <?php if ($t['new_logbook_serial']): ?><dt>New logbook</dt><dd><?= e((string)$t['new_logbook_serial']) ?></dd><?php endif; ?>
                <dt>Financier</dt><dd class="<?= $t['financier'] ? '' : 'muted' ?>"><?= e((string)($t['financier'] ?: 'None')) ?></dd>
                <dt>NTSA reference</dt><dd class="<?= $t['ntsa_reference'] ? '' : 'muted' ?>"><?= e((string)($t['ntsa_reference'] ?: 'Not lodged yet')) ?></dd>
                <dt>Fee</dt><dd class="<?= $t['fee'] !== null ? '' : 'muted' ?>"><?= $t['fee'] !== null ? e($money($t['fee'])) . ' · paid by ' . e(strtolower($payers[$t['fee_paid_by']] ?? 'the buyer')) : 'Not recorded' ?></dd>
                <?php if ($t['lead_id']): ?><dt>Sale</dt><dd><a href="<?= BASE_URL ?>/modules/crm/view_lead.php?id=<?= (int)$t['lead_id'] ?>">Open the lead</a></dd><?php endif; ?>
                <?php if ($t['client_id']): ?><dt>Client</dt><dd><a href="<?= BASE_URL ?>/modules/clients/view.php?id=<?= (int)$t['client_id'] ?>">Open the client</a></dd><?php endif; ?>
            </dl>
            <?php if ($t['notes']): ?>
            <div class="mt-3 small" style="white-space:pre-line;color:var(--text-2)"><?= e((string)$t['notes']) ?></div>
            <?php endif; ?>
        </div>
    </section>

    <!-- ── What has happened ────────────────────────────────────────────── -->
    <section class="lb-card" id="timeline">
        <div class="lb-card-h"><span class="ic"><i class="fa fa-clock-rotate-left"></i></span>Timeline</div>
        <div class="lb-card-b">
            <?php if ($canEdit): ?>
            <form method="POST" class="d-flex gap-2 mb-3">
                <input type="hidden" name="act" value="note">
                <input type="text" name="note" class="form-control" maxlength="500" placeholder="Add a note: a call to NTSA, a document chased…" required>
                <button class="btn btn-outline-primary" title="Add the note"><i class="fa fa-plus"></i></button>
            </form>
            <?php endif; ?>
            <?php if (!$events): ?>
            <p class="text-muted small mb-0">Nothing recorded yet.</p>
            <?php else: ?>
            <ul class="lb-time">
                <?php foreach ($events as $ev):
                    $es = (string)($ev['status'] ?? '');
                    [, $ei, $et] = $es !== '' && isset($statuses[$es]) ? $statuses[$es] : ['', 'fa-pen', 'open'];
                ?>
                <li class="s-<?= e($et) ?>">
                    <span class="ic"><i class="fa <?= e($ei) ?>"></i></span>
                    <div class="tx">
                        <?= e((string)$ev['note']) ?>
                        <small><?= e(fmtDate($ev['created_at'], 'j M Y, H:i')) ?><?= $ev['user_name'] ? ' · ' . e($ev['user_name']) : '' ?></small>
                    </div>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>
    </section>
</div>
</div>

</div><!-- /.ld -->
<?php include __DIR__ . '/../../includes/footer.php'; ?>
