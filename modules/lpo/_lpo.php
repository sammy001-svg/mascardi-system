<?php
/**
 * Purchase orders: what more than one page needs to agree on.
 *
 * The workshop orders the parts for one job from several suppliers: filters
 * from one, brake pads from another, trim from a third. Each supplier must get
 * its own order with its own number, because each one is a separate document
 * with a separate counterparty: it is sent to them, acknowledged by them,
 * delivered against and paid. One order addressed to three suppliers is not a
 * purchase order at all.
 *
 * So the order form lets every line name its supplier, and saving produces one
 * LPO per supplier. lpoCreateBatch() does that in a single transaction: either
 * every supplier's order is raised, numbered and itemised, or none is. A
 * half-issued set, where two suppliers have numbers and the third does not,
 * is the one outcome the workshop could not recover from cleanly.
 *
 * The orders raised together share a batch reference. It is what lets each of
 * them say "raised together with LPO-0042 (Supplier B)", and what lets the set
 * be printed as one document.
 */

if (!function_exists('lpoSchemaEnsure')) {

/**
 * The columns the order pages rely on, added once if a database predates them.
 *
 * Each column is checked before it is added. The pages used to fire a blind
 * ALTER on every load and swallow the "duplicate column" error, which costs a
 * failing DDL statement per page view and, inside MySQL, an implicit commit of
 * any open transaction.
 */
function lpoSchemaEnsure(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $have = [];
        foreach ($db->query("SHOW COLUMNS FROM lpo")->fetchAll(PDO::FETCH_ASSOC) as $c) $have[$c['Field']] = true;
        if (!isset($have['parts_request_id'])) $db->exec("ALTER TABLE lpo ADD COLUMN parts_request_id INT NULL");
        // The quotation an order was raised from, so the two can be read back
        // against each other once the parts arrive and the client is invoiced.
        if (!isset($have['quotation_id']))     $db->exec("ALTER TABLE lpo ADD COLUMN quotation_id INT NULL");
        // Orders raised together, one per supplier, from one form.
        if (!isset($have['batch_ref'])) {
            $db->exec("ALTER TABLE lpo ADD COLUMN batch_ref VARCHAR(24) NULL");
            try { $db->exec("CREATE INDEX idx_lpo_batch ON lpo (batch_ref)"); } catch (\Throwable $_e) {}
        }
        // Let quotations remember the parts/quote request they were raised from,
        // so advancing Quotation -> LPO automatically carries both links.
        dbEnsureColumn($db, 'quotations', 'parts_request_id', 'INT NULL AFTER job_id');
        if (getSetting('quotations_pr_backfill_v1', '') !== '1') {
            try {
                $db->exec("
                    UPDATE quotations q
                       SET q.parts_request_id = (
                           SELECT CASE WHEN COUNT(*) = 1 THEN MAX(pr.id) END
                             FROM parts_requests pr
                            WHERE pr.job_id = q.job_id
                              AND pr.status <> 'rejected'
                       )
                     WHERE q.parts_request_id IS NULL
                       AND q.job_id IS NOT NULL
                ");
                $db->prepare("INSERT INTO settings (setting_key, setting_value)
                              VALUES ('quotations_pr_backfill_v1', '1')
                              ON DUPLICATE KEY UPDATE setting_value = '1'")->execute();
            } catch (\Throwable $_e) {}
        }
    } catch (\Throwable $e) {
        // A restricted database user must not take the order pages down over a
        // column it cannot add; what is already there still works.
        error_log('lpoSchemaEnsure: ' . $e->getMessage());
    }
}

/** Active suppliers, id => row, in name order. */
function lpoSuppliers(PDO $db): array
{
    $out = [];
    $st = $db->query("SELECT id, name, contact_person, phone, email FROM suppliers WHERE status = 'active' ORDER BY name");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $s) $out[(int)$s['id']] = $s;
    return $out;
}

/**
 * Raise one LPO per supplier.
 *
 * @param array $h       what every order in the set shares: date, expected_delivery,
 *                       tax_rate, delivery_address, notes, approved_by,
 *                       parts_request_id, quotation_id, job_id
 * @param array $groups  supplier id => list of lines, each
 *                       ['desc', 'inv_id', 'qty', 'unit', 'price']
 * @return array{batch: ?string, lpos: list<array{id:int, number:string, supplier_id:int,
 *               lines:int, subtotal:float, tax:float, total:float}>}
 *
 * Runs in its own transaction unless the caller already holds one. Throws on
 * failure, after undoing everything it did.
 */
function lpoCreateBatch(PDO $db, array $h, array $groups): array
{
    lpoSchemaEnsure($db);   // before the transaction: DDL would end it
    if (!$groups) throw new InvalidArgumentException('There is nothing to order.');

    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        // A batch reference only when there is a batch. One order on its own
        // has no siblings to point at.
        $batch  = count($groups) > 1 ? 'B' . date('ymd') . strtoupper(bin2hex(random_bytes(4))) : null;
        $prefix = getSetting('lpo_prefix', 'LPO');
        $tax    = max(0.0, (float)($h['tax_rate'] ?? 0));

        $insLpo = $db->prepare("
            INSERT INTO lpo (lpo_number, supplier_id, parts_request_id, quotation_id, job_id, batch_ref,
                             date, expected_delivery, tax_rate, subtotal, tax_amount, total,
                             delivery_address, notes, approved_by)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
        $insItem = $db->prepare("
            INSERT INTO lpo_items (lpo_id, inventory_id, description, quantity, unit, unit_price, total)
            VALUES (?,?,?,?,?,?,?)");

        $made = [];
        foreach ($groups as $supplierId => $lines) {
            $subtotal = 0.0;
            foreach ($lines as $l) $subtotal += round((float)$l['qty'] * (float)$l['price'], 2);
            $taxAmt = round($subtotal * $tax / 100, 2);
            $total  = $subtotal + $taxAmt;

            // Each order its own number. nextNumber() reads the highest issued
            // through this same connection, so it sees the order raised a line
            // above inside this transaction and hands out the next one.
            $number = nextNumber('lpo', 'lpo_number', $prefix);
            $insLpo->execute([
                $number, (int)$supplierId,
                $h['parts_request_id'] ?: null, $h['quotation_id'] ?: null, $h['job_id'] ?: null, $batch,
                $h['date'], $h['expected_delivery'] ?: null, $tax, $subtotal, $taxAmt, $total,
                (string)($h['delivery_address'] ?? ''), (string)($h['notes'] ?? ''), (string)($h['approved_by'] ?? ''),
            ]);
            $lpoId = (int)$db->lastInsertId();

            foreach ($lines as $l) {
                $qty   = (float)$l['qty'];
                $price = (float)$l['price'];
                $insItem->execute([$lpoId, $l['inv_id'] ?: null, $l['desc'], $qty,
                                   $l['unit'] !== '' ? $l['unit'] : 'piece', $price, round($qty * $price, 2)]);
            }
            $made[] = ['id' => $lpoId, 'number' => $number, 'supplier_id' => (int)$supplierId,
                       'lines' => count($lines), 'subtotal' => $subtotal, 'tax' => $taxAmt, 'total' => $total];
        }

        if ($own) $db->commit();
    } catch (\Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }

    foreach ($made as $m) {
        logActivity('create', 'lpo', $m['id'], 'Created LPO ' . $m['number']
            . ($batch ? ' (one of ' . count($made) . ' raised together, batch ' . $batch . ')' : ''));
    }
    return ['batch' => $batch, 'lpos' => $made];
}

/**
 * The orders raised together with one LPO, or in one batch, with their
 * suppliers. In number order, which is the order they were raised in.
 */
function lpoBatch(PDO $db, string $batch): array
{
    if ($batch === '') return [];
    lpoSchemaEnsure($db);
    $st = $db->prepare("
        SELECT l.*, s.name AS supplier_name, s.contact_person, s.phone AS supplier_phone,
               s.email AS supplier_email, s.address AS supplier_address, s.pin_number AS supplier_pin,
               (SELECT COUNT(*) FROM lpo_items li WHERE li.lpo_id = l.id) AS line_count
          FROM lpo l
          JOIN suppliers s ON s.id = l.supplier_id
         WHERE l.batch_ref = ?
         ORDER BY l.id");
    $st->execute([$batch]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

} // function_exists('lpoSchemaEnsure')
