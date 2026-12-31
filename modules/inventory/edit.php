<?php
/**
 * Change a part's details. The quantity is not on this form: it moves through
 * Stock in / out (adjust.php), so every movement is on record. The form itself
 * is _form.php, shared with add.php.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_parts.php';
requireLogin();
canWrite('inventory') || die('Permission denied.');
$pageTitle  = 'Edit Part';
$pageStyles = ['parts_inventory.css'];
$db = getDB();
piEnsureColumns($db);

$id = (int)($_GET['id'] ?? 0);
if (!$id) redirect(BASE_URL . '/modules/inventory/index.php');

$st = $db->prepare("SELECT * FROM inventory WHERE id=?");
$st->execute([$id]);
$item = $st->fetch();
if (!$item) { setFlash('error', 'Part not found.'); redirect(BASE_URL . '/modules/inventory/index.php'); }

$suppliers = $db->query("SELECT id, name FROM suppliers WHERE status='active' ORDER BY name")->fetchAll();
// A part whose supplier has since been made inactive keeps it in the list,
// or saving the form would quietly take the supplier off the part.
if (!empty($item['supplier_id']) && !in_array((int)$item['supplier_id'], array_map(static fn($s) => (int)$s['id'], $suppliers), true)) {
    $st = $db->prepare("SELECT id, name FROM suppliers WHERE id=?");
    $st->execute([(int)$item['supplier_id']]);
    if ($old = $st->fetch()) $suppliers[] = ['id' => $old['id'], 'name' => $old['name'] . ' (inactive)'];
}
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    [$d, $error] = piReadForm($_POST, false);
    // A unit typed in before the list was fixed stays as it is.
    $postedUnit = trim((string)($_POST['unit'] ?? ''));
    if ($postedUnit !== '' && $postedUnit === (string)$item['unit']) $d['unit'] = $postedUnit;
    if ($error === '') {
        try {
            $db->prepare("
                UPDATE inventory SET
                    part_number=?, part_name=?, description=?, category=?,
                    brand=?, make=?, model=?, code=?,
                    unit=?, unit_price=?, selling_price=?, reorder_level=?, reorder_qty=?, supplier_id=?
                WHERE id=?
            ")->execute([
                $d['part_number'] !== '' ? $d['part_number'] : null,
                $d['part_name'], $d['description'], $d['category'],
                $d['brand'] ?: null, $d['make'] ?: null, $d['model'] ?: null, $d['code'] ?: null,
                $d['unit'], $d['unit_price'], $d['selling_price'], $d['reorder_level'], $d['reorder_qty'], $d['supplier_id'],
                $id,
            ]);

            // What changed, for the audit trail.
            $was = [];
            $now = [];
            foreach (['part_number', 'part_name', 'category', 'brand', 'make', 'model', 'code', 'unit',
                      'unit_price', 'selling_price', 'reorder_level', 'reorder_qty', 'supplier_id'] as $k) {
                $old = $item[$k] ?? null;
                $new = $d[$k] ?? null;
                $same = is_numeric($old) && is_numeric($new) ? abs((float)$old - (float)$new) < 0.001
                                                             : (string)$old === (string)$new;
                if (!$same) { $was[$k] = $old; $now[$k] = $new; }
            }
            if ($now) {
                logActivity('update', 'inventory', $id,
                    'Edited part ' . $d['part_name'] . ': ' . implode(', ', array_keys($now)), $was, $now);
            }

            setFlash('success', 'Saved ' . $d['part_name'] . '.');
            redirect(BASE_URL . '/modules/inventory/index.php');
        } catch (PDOException $e) {
            $error = $e->getCode() === '23000'
                ? 'Part number ' . $d['part_number'] . ' belongs to another part. Use a different number.'
                : 'The changes could not be saved: ' . $e->getMessage();
        }
    }
}

$moves = [];
try {
    $st = $db->prepare("SELECT transaction_type, quantity, balance, notes, created_at
                          FROM inventory_transactions WHERE inventory_id=?
                         ORDER BY created_at DESC, id DESC LIMIT 4");
    $st->execute([$id]);
    $moves = $st->fetchAll();
} catch (\Throwable $e) { $moves = []; }

$f     = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $item;
$sugg  = piSuggestions($db);
$mode  = 'edit';
$added = 0;
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/_form.php';
include __DIR__ . '/../../includes/footer.php';
