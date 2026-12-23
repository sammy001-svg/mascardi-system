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
        $isSqlite = $db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite';
        $colsOf = static function (string $tbl) use ($db, $isSqlite): array {
            $have = [];
            try {
                if ($isSqlite) {
                    foreach ($db->query("PRAGMA table_info(`{$tbl}`)")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                        $have[$c['name']] = true;
                    }
                } else {
                    foreach ($db->query("SHOW COLUMNS FROM `{$tbl}`")->fetchAll(PDO::FETCH_ASSOC) as $c) {
                        $have[$c['Field']] = true;
                    }
                }
            } catch (\Throwable $_e) {}
            return $have;
        };

        $have = $colsOf('lpo');
        if ($have) {
            if (!isset($have['parts_request_id'])) $db->exec("ALTER TABLE lpo ADD COLUMN parts_request_id INT NULL");
            if (!isset($have['quotation_id']))     $db->exec("ALTER TABLE lpo ADD COLUMN quotation_id INT NULL");
            if (!isset($have['batch_ref'])) {
                $db->exec("ALTER TABLE lpo ADD COLUMN batch_ref VARCHAR(24) NULL");
                try { $db->exec("CREATE INDEX idx_lpo_batch ON lpo (batch_ref)"); } catch (\Throwable $_e) {}
            }
            if (!isset($have['payment_status'])) {
                $db->exec("ALTER TABLE lpo ADD COLUMN payment_status VARCHAR(20) NOT NULL DEFAULT 'unpaid'");
            }
            if (!isset($have['amount_paid'])) {
                $db->exec("ALTER TABLE lpo ADD COLUMN amount_paid DECIMAL(15,2) NOT NULL DEFAULT 0");
            }
        }

        // Expenses columns so every LPO automatically creates/updates one linked expense record
        $expHave = $colsOf('expenses');
        if ($expHave) {
            if (!isset($expHave['lpo_id'])) {
                $db->exec("ALTER TABLE expenses ADD COLUMN lpo_id INT NULL");
                try { $db->exec("CREATE INDEX idx_exp_lpo ON expenses (lpo_id)"); } catch (\Throwable $_e) {}
            }
            if (!isset($expHave['payment_status'])) {
                $db->exec("ALTER TABLE expenses ADD COLUMN payment_status VARCHAR(20) NOT NULL DEFAULT 'paid'");
            }
        }

        if ($isSqlite) {
            $db->exec("
                CREATE TABLE IF NOT EXISTS lpo_payments (
                    id             INTEGER PRIMARY KEY AUTOINCREMENT,
                    lpo_id         INTEGER NOT NULL,
                    payment_number TEXT NULL,
                    amount         REAL NOT NULL DEFAULT 0,
                    payment_date   TEXT NOT NULL,
                    payment_method TEXT NOT NULL DEFAULT 'bank',
                    reference      TEXT NULL,
                    notes          TEXT NULL,
                    account_id     INTEGER NULL,
                    recorded_by    INTEGER NULL,
                    created_at     TEXT DEFAULT CURRENT_TIMESTAMP,
                    voided_at      TEXT NULL,
                    voided_by      INTEGER NULL,
                    void_reason    TEXT NULL
                )");
        } else {
            $db->exec("
                CREATE TABLE IF NOT EXISTS lpo_payments (
                    id             INT AUTO_INCREMENT PRIMARY KEY,
                    lpo_id         INT NOT NULL,
                    payment_number VARCHAR(30) NULL,
                    amount         DECIMAL(15,2) NOT NULL DEFAULT 0,
                    payment_date   DATE NOT NULL,
                    payment_method VARCHAR(30) NOT NULL DEFAULT 'bank',
                    reference      VARCHAR(120) NULL,
                    notes          VARCHAR(255) NULL,
                    account_id     INT NULL,
                    recorded_by    INT NULL,
                    created_at     TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    voided_at      DATETIME NULL,
                    voided_by      INT NULL,
                    void_reason    VARCHAR(255) NULL,
                    KEY idx_lp_lpo  (lpo_id, voided_at),
                    KEY idx_lp_acct (account_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        }

        if (!$isSqlite) {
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
        }

        // Record every existing non-cancelled LPO that does not yet have a linked expense
        if (function_exists('getSetting') && getSetting('lpo_expense_backfill_v1', '') !== '1') {
            lpoBackfillExpenses($db);
            if (!$isSqlite) {
                try {
                    $db->prepare("INSERT INTO settings (setting_key, setting_value)
                                  VALUES ('lpo_expense_backfill_v1', '1')
                                  ON DUPLICATE KEY UPDATE setting_value = '1'")->execute();
                } catch (\Throwable $_e) {}
            }
        }
    } catch (\Throwable $e) {
        // A restricted database user must not take the order pages down over a
        // column it cannot add; what is already there still works.
        error_log('lpoSchemaEnsure: ' . $e->getMessage());
    }
}

/** Payment permissions on LPOs (accessible to both Workshop LPO writers and Finance). */
function lpoCanPay(): bool
{
    return canWrite('lpo') || canWrite('expenses') || canWrite('payments');
}

function lpoCanVoidPayment(): bool
{
    return function_exists('isSuperAdmin') && isSuperAdmin()
        || (function_exists('hasRole') && hasRole(['admin', 'finance_manager']));
}

function lpoPaymentStatusFor(float $total, float $paid): string
{
    if ($total > 0 && $paid >= $total - 0.009) return 'paid';
    if ($paid > 0.009) return 'partial';
    return 'unpaid';
}

/**
 * Ensures every non-cancelled LPO has a corresponding row in `expenses`
 * matching its total and live payment status (unpaid, partial, or paid).
 */
function lpoSyncExpense(PDO $db, int $lpoId, ?int $userId = null): void
{
    if ($lpoId <= 0) return;
    try {
        $st = $db->prepare("
            SELECT l.*, s.name AS supplier_name
              FROM lpo l
         LEFT JOIN suppliers s ON s.id = l.supplier_id
             WHERE l.id = ?");
        $st->execute([$lpoId]);
        $lpo = $st->fetch(PDO::FETCH_ASSOC);
        if (!$lpo || (string)$lpo['status'] === 'cancelled') {
            $db->prepare("DELETE FROM expenses WHERE lpo_id = ?")->execute([$lpoId]);
            return;
        }

        $ps = $db->prepare("
            SELECT COALESCE(SUM(amount), 0) AS paid, COUNT(*) AS cnt
              FROM lpo_payments
             WHERE lpo_id = ? AND voided_at IS NULL");
        $ps->execute([$lpoId]);
        $pRow = $ps->fetch(PDO::FETCH_ASSOC) ?: ['paid' => 0, 'cnt' => 0];
        $paid = round((float)$pRow['paid'], 2);

        $latest = null;
        if ($paid > 0.009) {
            $ls = $db->prepare("
                SELECT payment_method, payment_date, payment_number, reference
                  FROM lpo_payments
                 WHERE lpo_id = ? AND voided_at IS NULL
              ORDER BY payment_date DESC, id DESC LIMIT 1");
            $ls->execute([$lpoId]);
            $latest = $ls->fetch(PDO::FETCH_ASSOC) ?: null;
        }

        $total     = round((float)$lpo['total'], 2);
        $payStatus = lpoPaymentStatusFor($total, $paid);
        $balance   = max(0.0, round($total - $paid, 2));

        $db->prepare("UPDATE lpo SET amount_paid = ?, payment_status = ? WHERE id = ?")
           ->execute([$paid, $payStatus, $lpoId]);

        $supplier = trim((string)($lpo['supplier_name'] ?? '')) ?: 'Supplier';
        $desc     = 'LPO ' . $lpo['lpo_number'] . ' — ' . $supplier;
        $method   = $paid > 0.009 && !empty($latest['payment_method'])
                  ? (string)$latest['payment_method']
                  : 'unpaid';
        $notes    = $payStatus === 'paid'
                  ? 'Paid LPO (' . number_format($paid, 2) . ')'
                  : ($payStatus === 'partial'
                      ? 'Partially paid LPO: paid ' . number_format($paid, 2) . ', balance ' . number_format($balance, 2)
                      : 'Unpaid LPO — balance ' . number_format($balance, 2));
        $expDate  = (string)($lpo['date'] ?: date('Y-m-d'));

        $ex = $db->prepare("SELECT id FROM expenses WHERE lpo_id = ? ORDER BY id ASC LIMIT 1");
        $ex->execute([$lpoId]);
        $expId = (int)$ex->fetchColumn();

        if ($expId > 0) {
            $db->prepare("
                UPDATE expenses
                   SET category = 'lpo',
                       description = ?,
                       amount = ?,
                       expense_date = ?,
                       payment_method = ?,
                       payment_status = ?,
                       reference = ?,
                       vendor = ?,
                       notes = ?,
                       account_id = NULL
                 WHERE id = ?")
               ->execute([
                   $desc, $total, $expDate, $method, $payStatus,
                   (string)$lpo['lpo_number'], $supplier, $notes, $expId,
               ]);
        } else {
            $expNum = nextNumber('expenses', 'expense_number', 'EXP');
            $recBy  = $userId ?: (function_exists('authUser') ? ((int)(authUser()['id'] ?? 0) ?: null) : null);
            $db->prepare("
                INSERT INTO expenses
                    (expense_number, lpo_id, category, description, amount, expense_date,
                     payment_method, payment_status, reference, vendor, notes, recorded_by, account_id)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,NULL)")
               ->execute([
                   $expNum, $lpoId, 'lpo', $desc, $total, $expDate,
                   $method, $payStatus, (string)$lpo['lpo_number'], $supplier, $notes, $recBy,
               ]);
        }
    } catch (\Throwable $e) {
        error_log('lpoSyncExpense(' . $lpoId . '): ' . $e->getMessage());
    }
}

/** Syncs all existing non-cancelled LPOs into `expenses` if they lack a row. */
function lpoBackfillExpenses(PDO $db): int
{
    $count = 0;
    try {
        $ids = $db->query("
            SELECT l.id
              FROM lpo l
         LEFT JOIN expenses e ON e.lpo_id = l.id
             WHERE l.status <> 'cancelled' AND e.id IS NULL
          ORDER BY l.id ASC")->fetchAll(PDO::FETCH_COLUMN);
        foreach ($ids as $lid) {
            lpoSyncExpense($db, (int)$lid);
            $count++;
        }
    } catch (\Throwable $e) {
        error_log('lpoBackfillExpenses: ' . $e->getMessage());
    }
    return $count;
}

/** Payments recorded against an LPO, newest last. */
function lpoPaymentsFor(PDO $db, int $lpoId, bool $includeVoided = false): array
{
    if ($lpoId <= 0) return [];
    try {
        $hasAccts = false;
        try {
            if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
                $hasAccts = (bool)$db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='cash_accounts'")->fetchColumn();
            } else {
                $hasAccts = (bool)$db->query("SHOW TABLES LIKE 'cash_accounts'")->fetchColumn();
            }
        } catch (\Throwable $_e) {}
        $acctSel  = $hasAccts ? 'ca.name AS account_name' : "'' AS account_name";
        $acctJoin = $hasAccts ? 'LEFT JOIN cash_accounts ca ON ca.id = p.account_id' : '';
        $st = $db->prepare("
            SELECT p.*, u.name AS by_name, v.name AS voided_by_name, {$acctSel}
              FROM lpo_payments p
         LEFT JOIN users u ON u.id = p.recorded_by
         LEFT JOIN users v ON v.id = p.voided_by
         {$acctJoin}
             WHERE p.lpo_id = ?" . ($includeVoided ? '' : ' AND p.voided_at IS NULL') . "
          ORDER BY p.payment_date ASC, p.id ASC");
        $st->execute([$lpoId]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        error_log('lpoPaymentsFor: ' . $e->getMessage());
        return [];
    }
}

/** Linked expense row for an LPO, or null. */
function lpoLinkedExpense(PDO $db, int $lpoId): ?array
{
    if ($lpoId <= 0) return null;
    try {
        $st = $db->prepare("SELECT * FROM expenses WHERE lpo_id = ? LIMIT 1");
        $st->execute([$lpoId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (\Throwable $e) {
        return null;
    }
}

function lpoNextPaymentNumber(PDO $db): string
{
    $yr = date('Y');
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM lpo_payments WHERE payment_number LIKE ?");
        $st->execute(["LPAY-{$yr}-%"]);
        $n = (int)$st->fetchColumn() + 1;
    } catch (\Throwable $e) { $n = 1; }
    return 'LPAY-' . $yr . '-' . str_pad((string)$n, 4, '0', STR_PAD_LEFT);
}

/**
 * Record a full or partial payment on an LPO and update its linked expense.
 *
 * @return array{ok:bool, error:string, id:int, payment_number:string, paid:float, balance:float, payment_status:string}
 */
function lpoRecordPayment(PDO $db, int $lpoId, array $in, int $userId = 0): array
{
    lpoSchemaEnsure($db);
    $fail = static fn(string $err) => [
        'ok' => false, 'error' => $err, 'id' => 0, 'payment_number' => '',
        'paid' => 0.0, 'balance' => 0.0, 'payment_status' => 'unpaid',
    ];

    $st = $db->prepare("SELECT * FROM lpo WHERE id = ?");
    $st->execute([$lpoId]);
    $lpo = $st->fetch(PDO::FETCH_ASSOC);
    if (!$lpo) return $fail('LPO not found.');
    if ((string)$lpo['status'] === 'cancelled') return $fail('Cancelled LPOs cannot be paid.');

    $amount = round((float)($in['amount'] ?? 0), 2);
    if ($amount <= 0) return $fail('Payment amount must be greater than zero.');

    $curPaid = (float)$db->query("SELECT COALESCE(SUM(amount), 0) FROM lpo_payments WHERE lpo_id = " . (int)$lpoId . " AND voided_at IS NULL")->fetchColumn();
    $total   = round((float)$lpo['total'], 2);
    $balance = max(0.0, round($total - $curPaid, 2));
    if ($balance <= 0.009) return $fail('This LPO is already paid in full.');
    if ($amount > $balance + 0.009) {
        return $fail('Payment exceeds the remaining balance of KES ' . number_format($balance, 2) . '.');
    }

    $payDate = trim((string)($in['payment_date'] ?? ''));
    if ($payDate === '' || !strtotime($payDate)) {
        $payDate = date('Y-m-d');
    } else {
        $payDate = date('Y-m-d', strtotime($payDate));
    }

    $allowedMethods = ['bank', 'mpesa', 'cash', 'cheque'];
    $method = strtolower(trim((string)($in['payment_method'] ?? 'bank')));
    if (!in_array($method, $allowedMethods, true)) $method = 'bank';

    $accountId = !empty($in['account_id']) ? (int)$in['account_id'] : null;
    $ref       = mb_substr(trim((string)($in['reference'] ?? '')), 0, 120) ?: null;
    $notes     = mb_substr(trim((string)($in['notes'] ?? '')), 0, 255) ?: null;
    $payNum    = lpoNextPaymentNumber($db);

    $own = !$db->inTransaction();
    try {
        if ($own) $db->beginTransaction();
        $db->prepare("
            INSERT INTO lpo_payments
                (lpo_id, payment_number, amount, payment_date, payment_method, reference, notes, account_id, recorded_by)
            VALUES (?,?,?,?,?,?,?,?,?)")
           ->execute([$lpoId, $payNum, $amount, $payDate, $method, $ref, $notes, $accountId, $userId ?: null]);
        $payId = (int)$db->lastInsertId();

        lpoSyncExpense($db, $lpoId, $userId ?: null);
        if ($own) $db->commit();
    } catch (\Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        error_log('lpoRecordPayment: ' . $e->getMessage());
        return $fail('Could not save LPO payment: ' . $e->getMessage());
    }

    $newPaid    = round($curPaid + $amount, 2);
    $newBalance = max(0.0, round($total - $newPaid, 2));
    $newStatus  = lpoPaymentStatusFor($total, $newPaid);

    try {
        logActivity('create', 'lpo_payments', $payId,
            "Payment {$payNum} of KES " . number_format($amount, 2) . " on LPO {$lpo['lpo_number']}");
    } catch (\Throwable $_e) {}

    return [
        'ok' => true, 'error' => '', 'id' => $payId, 'payment_number' => $payNum,
        'paid' => $newPaid, 'balance' => $newBalance, 'payment_status' => $newStatus,
    ];
}

/** Reverses a payment on an LPO and restores the linked expense payment status. */
function lpoVoidPayment(PDO $db, int $paymentId, int $userId = 0, string $reason = ''): array
{
    lpoSchemaEnsure($db);
    $st = $db->prepare("SELECT * FROM lpo_payments WHERE id = ?");
    $st->execute([$paymentId]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) return ['ok' => false, 'error' => 'Payment not found.'];
    if (!empty($p['voided_at'])) return ['ok' => false, 'error' => 'Payment is already voided.'];

    $reason = mb_substr(trim($reason), 0, 255) ?: 'Voided';
    $own = !$db->inTransaction();
    try {
        if ($own) $db->beginTransaction();
        $db->prepare("UPDATE lpo_payments SET voided_at = CURRENT_TIMESTAMP, voided_by = ?, void_reason = ? WHERE id = ?")
           ->execute([$userId ?: null, $reason, $paymentId]);
        lpoSyncExpense($db, (int)$p['lpo_id'], $userId ?: null);
        if ($own) $db->commit();
    } catch (\Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'error' => 'Could not void payment: ' . $e->getMessage()];
    }
    try {
        logActivity('update', 'lpo_payments', $paymentId, "Voided LPO payment {$p['payment_number']}: {$reason}");
    } catch (\Throwable $_e) {}
    return ['ok' => true, 'error' => ''];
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
            lpoSyncExpense($db, $lpoId);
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
