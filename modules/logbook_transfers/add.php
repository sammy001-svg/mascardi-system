<?php
/**
 * Open a logbook transfer. Opens as a pop-up over the page it was started from
 * (assets/js/modal-forms.js); saved, it goes to the transfer's own page.
 *
 * ?car_id= starts it for a car, filled in from what is known about the car's
 * owner and buyer.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_bootstrap.php';
requireWrite('logbook_transfers');

$db = getDB();
lbtEnsureSchema($db);

$d      = lbtBlank();
$errors = [];
$d['car_id'] = max(0, (int)($_GET['car_id'] ?? 0));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $d      = lbtFromPost($_POST);
    $errors = lbtValidate($db, $d);

    if (!$errors) {
        try {
            $cols = lbtColumns($d);
            $num  = nextNumber('logbook_transfers', 'transfer_number', 'LBT');
            $cols = ['transfer_number' => $num] + $cols + ['status' => 'pending', 'created_by' => (int)authUser()['id']];

            // Opened on a car whose logbook is held for a credit sale: it can
            // be prepared, but says from the start why it will wait.
            $hold = $d['direction'] !== 'to_company' ? lbtCreditHold($db, $d['car_id']) : null;

            $db->prepare("INSERT INTO logbook_transfers (" . implode(', ', array_keys($cols)) . ")
                          VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")")
               ->execute(array_values($cols));
            $id = (int)$db->lastInsertId();

            $docN = lbtDocCount($d);
            lbtLog($db, $id, 'pending', 'Transfer opened: ' . $d['from_name'] . ' to ' . $d['to_name']
                . ' · ' . $docN . ' of ' . count(lbtDocs()) . ' papers in hand'
                . ($hold ? ' · logbook held as security on credit account ' . ($hold['reference'] ?: '#' . $hold['id']) : ''));
            logActivity('create', 'logbook_transfers', $id, "Opened logbook transfer {$num}");

            setFlash('success', "Logbook transfer {$num} opened."
                . ($docN < count(lbtDocs()) ? ' Tick the papers off as they come in; it is lodged with NTSA once all six are in hand.' : ' All six papers are in hand: it is ready to lodge with NTSA.'));
            redirect(BASE_URL . '/modules/logbook_transfers/view.php?id=' . $id);
        } catch (\Throwable $e) {
            error_log('logbook add: ' . $e->getMessage());
            $errors[] = 'The transfer could not be saved. Try again.';
        }
    }
}

[$cars, $prefill] = lbtCarChoices($db);

$isEdit     = false;
$cancelHref = 'index.php';
$pageTitle  = 'New Logbook Transfer';
$pageStyles = ['leads.css', 'logbook.css'];
include __DIR__ . '/../../includes/header.php';
?>
<div class="ld">
    <header class="ld-head">
        <div class="ld-title">
            <span class="ld-title-ico"><i class="fa fa-book" aria-hidden="true"></i></span>
            <div>
                <h1>New logbook transfer</h1>
                <p>Moving a car's registered ownership from one name to another at NTSA.</p>
            </div>
        </div>
    </header>

    <?php include __DIR__ . '/_form.php'; ?>
</div>
<?php include __DIR__ . '/../../includes/footer.php'; ?>
