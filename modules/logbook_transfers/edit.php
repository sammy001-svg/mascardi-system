<?php
/**
 * Correct a logbook transfer's details: the car, the two names, the papers,
 * the logbook and NTSA particulars. Its step is not changed here; that is done
 * on its page, where each step records its date. A transfer that is finished
 * (handed over or cancelled) is a record and is not edited.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_bootstrap.php';
requireWrite('logbook_transfers');

$db = getDB();
lbtEnsureSchema($db);

$id = (int)($_GET['id'] ?? 0);
$st = $db->prepare("SELECT * FROM logbook_transfers WHERE id = ?");
$st->execute([$id]);
$t = $st->fetch(PDO::FETCH_ASSOC);
if (!$t) {
    setFlash('warning', 'That logbook transfer no longer exists.');
    redirect(BASE_URL . '/modules/logbook_transfers/index.php');
}
if (!lbtIsOpen((string)$t['status'])) {
    setFlash('info', $t['transfer_number'] . ' is ' . strtolower(lbtStatuses()[$t['status']][0]) . ', so its record is kept as it is.');
    redirect(BASE_URL . '/modules/logbook_transfers/view.php?id=' . $id);
}

$d = lbtBlank();
foreach ($d as $k => $_) {
    if (array_key_exists($k, $t)) $d[$k] = $t[$k] ?? '';
}
foreach (['car_id', 'lead_id', 'client_id'] as $k) $d[$k] = (int)$d[$k];
foreach (array_keys(lbtDocs()) as $k) $d[$k] = (int)$d[$k];
if (!array_key_exists((string)$d['fee_paid_by'], lbtPayers())) $d['fee_paid_by'] = 'buyer';
if (!array_key_exists((string)$d['direction'], lbtDirections())) $d['direction'] = 'to_buyer';
$d['fee'] = $t['fee'] !== null ? rtrim(rtrim(number_format((float)$t['fee'], 2, '.', ''), '0'), '.') : '';
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $d      = lbtFromPost($_POST);
    $errors = lbtValidate($db, $d, $id);
    if (!$errors) {
        try {
            $cols = lbtColumns($d);
            $set  = implode(', ', array_map(static fn($c) => "$c = ?", array_keys($cols)));
            $db->prepare("UPDATE logbook_transfers SET $set WHERE id = ?")->execute(array_merge(array_values($cols), [$id]));

            // Say what changed, in words, on the timeline.
            $labels = [
                'car_id' => 'car', 'direction' => 'direction', 'from_name' => 'current owner', 'to_name' => 'new owner',
                'from_id_number' => "current owner's ID", 'to_id_number' => "new owner's ID",
                'from_kra_pin' => "current owner's KRA PIN", 'to_kra_pin' => "new owner's KRA PIN",
                'logbook_serial' => 'logbook serial', 'financier' => 'financier', 'ntsa_reference' => 'NTSA reference',
                'fee' => 'fee', 'fee_paid_by' => 'who pays the fee',
            ];
            $changed = [];
            foreach ($labels as $k => $lbl) {
                if ((string)($t[$k] ?? '') !== (string)($cols[$k] ?? '')
                    && !($k === 'fee' && (float)$t[$k] === (float)$cols[$k] && $t[$k] !== null && $cols[$k] !== null)) {
                    $changed[] = $lbl;
                }
            }
            $docsBefore = lbtDocCount($t);
            $docsAfter  = lbtDocCount($d);
            if ($docsBefore !== $docsAfter) $changed[] = "papers ({$docsBefore} → {$docsAfter} of " . count(lbtDocs()) . ')';
            if ($changed) lbtLog($db, $id, null, 'Details corrected: ' . implode(', ', $changed));
            logActivity('update', 'logbook_transfers', $id, "Edited logbook transfer {$t['transfer_number']}");

            setFlash('success', $t['transfer_number'] . ' saved.');
            redirect(BASE_URL . '/modules/logbook_transfers/view.php?id=' . $id);
        } catch (\Throwable $e) {
            error_log('logbook edit: ' . $e->getMessage());
            $errors[] = 'The changes could not be saved. Try again.';
        }
    }
}

[$cars, $prefill] = lbtCarChoices($db);

$isEdit     = true;
$cancelHref = 'view.php?id=' . $id;
$pageTitle  = 'Edit ' . $t['transfer_number'];
$pageStyles = ['leads.css', 'logbook.css'];
include __DIR__ . '/../../includes/header.php';
?>
<div class="ld">
    <header class="ld-head">
        <div class="ld-title">
            <span class="ld-title-ico"><i class="fa fa-pen" aria-hidden="true"></i></span>
            <div>
                <h1>Edit <?= e($t['transfer_number']) ?></h1>
                <p>Correct the details. Steps are moved on the transfer's own page.</p>
            </div>
        </div>
    </header>

    <?php include __DIR__ . '/_form.php'; ?>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
