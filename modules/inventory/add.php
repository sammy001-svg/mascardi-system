<?php
/**
 * Add a part to Parts Inventory. The form itself is _form.php, shared with
 * edit.php. "Save & add another" comes back here, empty, for the next box.
 */
require_once __DIR__ . '/../../includes/functions.php';
require_once __DIR__ . '/_parts.php';
requireLogin();
canWrite('inventory') || die('Permission denied.');
$pageTitle  = 'Add Part';
$pageStyles = ['parts_inventory.css'];
$db = getDB();
piEnsureColumns($db);
$error = '';
$added = max(0, (int)($_GET['added'] ?? 0));

$suppliers = $db->query("SELECT id, name FROM suppliers WHERE status='active' ORDER BY name")->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    [$d, $error] = piReadForm($_POST, true);
    if ($error === '') {
        try {
            $db->beginTransaction();
            $db->prepare("
                INSERT INTO inventory
                    (part_number, part_name, description, category,
                     brand, make, model, code,
                     quantity, unit, unit_price, selling_price, reorder_level, reorder_qty, supplier_id)
                VALUES (?,?,?,?, ?,?,?,?, ?,?,?,?,?,?,?)
            ")->execute([
                // An empty part number is stored as nothing at all: the column is
                // unique, and two parts without a number are not the same part.
                $d['part_number'] !== '' ? $d['part_number'] : null,
                $d['part_name'], $d['description'], $d['category'],
                $d['brand'] ?: null, $d['make'] ?: null, $d['model'] ?: null, $d['code'] ?: null,
                $d['quantity'], $d['unit'], $d['unit_price'], $d['selling_price'],
                $d['reorder_level'], $d['reorder_qty'], $d['supplier_id'],
            ]);
            $newId = (int)$db->lastInsertId();

            if ($d['quantity'] > 0) {
                $db->prepare("INSERT INTO inventory_transactions (inventory_id, transaction_type, quantity, balance, notes, created_by)
                              VALUES (?, 'in', ?, ?, 'Opening stock', ?)")
                   ->execute([$newId, $d['quantity'], $d['quantity'], authUser()['name']]);
            }
            $db->commit();

            logActivity('create', 'inventory', $newId,
                'Added part ' . $d['part_name'] . ($d['part_number'] !== '' ? ' (' . $d['part_number'] . ')' : '')
                . ', opening stock ' . piQty($d['quantity']) . ' ' . piUnitLabel($d['unit'], $d['quantity']));

            if (($_POST['then'] ?? '') === 'another') {
                setFlash('success', 'Saved ' . $d['part_name'] . '. Ready for the next one.');
                $next = ['added' => $added + 1];
                if (($_GET['modal'] ?? '') === '1') $next['modal'] = '1';
                redirect(BASE_URL . '/modules/inventory/add.php?' . http_build_query($next));
            }
            setFlash('success', 'Part added: ' . $d['part_name'] . '.');
            redirect(BASE_URL . '/modules/inventory/index.php');
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            $error = $e->getCode() === '23000'
                ? 'Part number ' . $d['part_number'] . ' is already on file. Use a different number, or edit that part instead.'
                : 'The part could not be saved: ' . $e->getMessage();
        }
    }
}

$f = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? $_POST
    : ['unit' => 'piece', 'quantity' => '0', 'reorder_level' => '5', 'reorder_qty' => '0',
       'unit_price' => '0', 'selling_price' => '0'];
$sugg  = piSuggestions($db);
$mode  = 'add';
$item  = null;
$moves = [];
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/_form.php';
include __DIR__ . '/../../includes/footer.php';
