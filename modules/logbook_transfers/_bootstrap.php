<?php
/**
 * Logbook transfers: a car's registered ownership moving from one name to
 * another at NTSA, from the documents to the new owner holding the logbook.
 *
 * A sale is not finished when the car leaves the yard. Until the logbook is in
 * the buyer's name the company is still the registered owner: of the car, of
 * its parking tickets, of whatever it is involved in. The same is true the
 * other way round for a car bought or taken in trade: until it is in the
 * company's name it cannot be sold on cleanly. These records follow each one:
 *
 *   Collecting documents → Lodged with NTSA → Approved → New logbook in hand
 *   → Handed over
 *
 * with On hold and Cancelled beside the line. A logbook kept back as security
 * on a credit sale (credit_agreements.logbook_held) holds the transfer: it is
 * not handed over until the account is completed and finance releases it.
 *
 * Every change of step is written to logbook_transfer_events, so the page can
 * say who moved it, when, and what they noted.
 */

if (!function_exists('lbtEnsureSchema')) {

function lbtEnsureSchema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    foreach ([
        "CREATE TABLE IF NOT EXISTS logbook_transfers (
            id                INT AUTO_INCREMENT PRIMARY KEY,
            transfer_number   VARCHAR(20)   NOT NULL,
            car_id            INT           NOT NULL,
            lead_id           INT           NULL,
            client_id         INT           NULL,
            direction         VARCHAR(20)   NOT NULL DEFAULT 'to_buyer',
            from_name         VARCHAR(150)  NOT NULL,
            from_id_number    VARCHAR(50)   NULL,
            from_kra_pin      VARCHAR(20)   NULL,
            from_phone        VARCHAR(30)   NULL,
            to_name           VARCHAR(150)  NOT NULL,
            to_id_number      VARCHAR(50)   NULL,
            to_kra_pin        VARCHAR(20)   NULL,
            to_phone          VARCHAR(30)   NULL,
            logbook_serial    VARCHAR(60)   NULL,
            new_logbook_serial VARCHAR(60)  NULL,
            financier         VARCHAR(150)  NULL,
            ntsa_reference    VARCHAR(80)   NULL,
            fee               DECIMAL(12,2) NULL,
            fee_paid_by       VARCHAR(20)   NULL,
            status            VARCHAR(20)   NOT NULL DEFAULT 'pending',
            held_from         VARCHAR(20)   NULL,
            hold_reason       VARCHAR(255)  NULL,
            doc_logbook       TINYINT(1)    NOT NULL DEFAULT 0,
            doc_seller_id     TINYINT(1)    NOT NULL DEFAULT 0,
            doc_seller_pin    TINYINT(1)    NOT NULL DEFAULT 0,
            doc_buyer_id      TINYINT(1)    NOT NULL DEFAULT 0,
            doc_buyer_pin     TINYINT(1)    NOT NULL DEFAULT 0,
            doc_transfer_form TINYINT(1)    NOT NULL DEFAULT 0,
            submitted_on      DATE          NULL,
            approved_on       DATE          NULL,
            collected_on      DATE          NULL,
            handed_over_on    DATE          NULL,
            handed_to_name    VARCHAR(150)  NULL,
            handed_to_id      VARCHAR(50)   NULL,
            notes             TEXT          NULL,
            created_by        INT           NULL,
            created_at        TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            updated_at        TIMESTAMP     DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            UNIQUE KEY uq_lbt_number (transfer_number),
            KEY idx_lbt_car (car_id),
            KEY idx_lbt_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS logbook_transfer_events (
            id          INT AUTO_INCREMENT PRIMARY KEY,
            transfer_id INT          NOT NULL,
            status      VARCHAR(20)  NULL,
            note        VARCHAR(500) NOT NULL,
            user_id     INT          NULL,
            created_at  TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            KEY idx_lbte_transfer (transfer_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ] as $sql) {
        try { $db->exec($sql); } catch (\Throwable $e) { error_log('logbook schema: ' . $e->getMessage()); }
    }
}

/** status => [label, icon, tone]. In the order a transfer moves, then the two off the line. */
function lbtStatuses(): array
{
    return [
        'pending'     => ['Collecting documents', 'fa-folder-open',  'pending'],
        'submitted'   => ['Lodged with NTSA',     'fa-paper-plane',  'submitted'],
        'approved'    => ['Approved by NTSA',     'fa-stamp',        'approved'],
        'collected'   => ['New logbook in hand',  'fa-book',         'collected'],
        'handed_over' => ['Handed over',          'fa-circle-check', 'handed_over'],
        'on_hold'     => ['On hold',              'fa-hand',         'on_hold'],
        'cancelled'   => ['Cancelled',            'fa-ban',          'cancelled'],
    ];
}

/** The line itself: each step and the step after it. */
function lbtSteps(): array
{
    return ['pending', 'submitted', 'approved', 'collected', 'handed_over'];
}

function lbtNext(string $status): ?string
{
    $steps = lbtSteps();
    $i = array_search($status, $steps, true);
    return ($i === false || $i === count($steps) - 1) ? null : $steps[$i + 1];
}

function lbtIsOpen(string $status): bool
{
    return !in_array($status, ['handed_over', 'cancelled'], true);
}

/** direction => [label, short label, icon] */
function lbtDirections(): array
{
    return [
        'to_buyer'    => ['From us to the buyer of a car we sold',          'To buyer',   'fa-arrow-right-from-bracket'],
        'to_company'  => ['Into our name: a car we bought or took in trade', 'Into our name', 'fa-arrow-right-to-bracket'],
        'third_party' => ['Between two other parties, handled for them',     'On behalf',  'fa-people-arrows'],
    ];
}

/** The papers NTSA needs, by column. */
function lbtDocs(): array
{
    return [
        'doc_logbook'       => ['Original logbook',                  'fa-book'],
        'doc_transfer_form' => ['Signed transfer form',              'fa-file-signature'],
        'doc_seller_id'     => ["Seller's ID or company certificate", 'fa-id-card'],
        'doc_seller_pin'    => ["Seller's KRA PIN",                  'fa-receipt'],
        'doc_buyer_id'      => ["Buyer's ID or company certificate",  'fa-id-card'],
        'doc_buyer_pin'     => ["Buyer's KRA PIN",                   'fa-receipt'],
    ];
}

/** Who pays the transfer fee. */
function lbtPayers(): array
{
    return ['company' => 'Us', 'buyer' => 'The buyer', 'seller' => 'The seller'];
}

/** How many of the papers are in hand. */
function lbtDocCount(array $t): int
{
    $n = 0;
    foreach (array_keys(lbtDocs()) as $k) $n += (int)($t[$k] ?? 0) ? 1 : 0;
    return $n;
}

/** "2019 Toyota Prado", with the plate or, failing that, the chassis. */
function lbtCarLabel(array $c, bool $withIdent = true): string
{
    $head = trim(((string)($c['year'] ?? '') !== '' ? $c['year'] . ' ' : '') . ($c['make'] ?? '') . ' ' . ($c['model'] ?? ''));
    if (!$withIdent) return $head;
    $ident = trim((string)($c['registration_number'] ?? '')) !== ''
        ? strtoupper((string)$c['registration_number'])
        : (string)($c['chassis_number'] ?? '');
    return $head . ($ident !== '' ? ' · ' . $ident : '');
}

/**
 * The credit account holding this car's logbook as security, if one is still
 * open: id, reference, status. The logbook does not go to the buyer until that
 * account is completed and finance clears the flag.
 */
function lbtCreditHold(PDO $db, int $carId): ?array
{
    if ($carId <= 0) return null;
    try {
        $st = $db->prepare("SELECT id, reference, status FROM credit_agreements
                             WHERE car_id = ? AND logbook_held = 1 AND status IN ('active','defaulted')
                          ORDER BY id DESC LIMIT 1");
        $st->execute([$carId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (\Throwable $e) {
        return null;   // no credit module on this database
    }
}

/** An open transfer already running for this car, other than $exceptId. */
function lbtOpenForCar(PDO $db, int $carId, int $exceptId = 0): ?array
{
    try {
        $st = $db->prepare("SELECT id, transfer_number, status FROM logbook_transfers
                             WHERE car_id = ? AND id <> ? AND status NOT IN ('handed_over','cancelled')
                          ORDER BY id DESC LIMIT 1");
        $st->execute([$carId, $exceptId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (\Throwable $e) {
        return null;
    }
}

/** Writes a line on the transfer's timeline. Never stops the change it records. */
function lbtLog(PDO $db, int $id, ?string $status, string $note): void
{
    try {
        $me = function_exists('authUser') ? authUser() : null;
        $db->prepare("INSERT INTO logbook_transfer_events (transfer_id, status, note, user_id) VALUES (?, ?, ?, ?)")
           ->execute([$id, $status, mb_substr($note, 0, 500), $me ? (int)$me['id'] : null]);
    } catch (\Throwable $e) {
        error_log('lbtLog: ' . $e->getMessage());
    }
}

/**
 * The cars a transfer can be raised for, with what is known about whoever is
 * on each side, so picking a car can fill the form in: its owner (a client's
 * car, a trade-in) and its buyer (the lead it was reserved for or sold to).
 *
 * @return array{0: array<int,array>, 1: array<int,array>} [cars, car id => prefill]
 */
function lbtCarChoices(PDO $db): array
{
    $cars = [];
    try {
        $cars = $db->query("SELECT c.id, c.make, c.model, c.year, c.color, c.registration_number,
                                   c.chassis_number, c.status, c.client_id
                              FROM cars c
                          ORDER BY (c.status IN ('delivered','sold','reserved')) DESC, c.make, c.model, c.year")
                   ->fetchAll(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        error_log('lbtCarChoices cars: ' . $e->getMessage());
    }

    // Owners: the client a car belongs to.
    $owners = [];
    foreach (['c.name, c.phone, c.id_number, c.kra_pin', 'c.name, c.phone, c.id_number, NULL AS kra_pin'] as $cols) {
        try {
            foreach ($db->query("SELECT c.id, $cols FROM clients c")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $owners[(int)$r['id']] = $r;
            }
            break;
        } catch (\Throwable $e) { $owners = []; }
    }

    // Buyers: the latest lead each car was reserved for or delivered to.
    $buyers = [];
    foreach (['l.id_number, l.kra_pin', 'NULL AS id_number, NULL AS kra_pin'] as $cols) {
        try {
            $rows = $db->query("SELECT l.id, l.pinned_car_id, l.client_id, l.name, l.phone, $cols
                                  FROM crm_leads l
                                 WHERE l.pinned_car_id IS NOT NULL
                                   AND l.stage IN ('reserved','import_order','delivered')
                              ORDER BY l.id ASC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) $buyers[(int)$r['pinned_car_id']] = $r;   // the latest wins
            break;
        } catch (\Throwable $e) { $buyers = []; }
    }

    $prefill = [];
    foreach ($cars as $c) {
        $id = (int)$c['id'];
        $o  = $owners[(int)($c['client_id'] ?? 0)] ?? null;
        $by = $buyers[$id] ?? null;
        // A buyer who became a client may have a fuller record there.
        $bc = $by && !empty($by['client_id']) ? ($owners[(int)$by['client_id']] ?? null) : null;
        $prefill[$id] = [
            'owner' => $o ? ['name' => $o['name'], 'phone' => $o['phone'], 'id' => $o['id_number'], 'pin' => $o['kra_pin']] : null,
            'buyer' => $by ? [
                'lead'   => (int)$by['id'],
                'client' => (int)($by['client_id'] ?? 0),
                'name'   => $by['name'],
                'phone'  => $by['phone'] ?: ($bc['phone'] ?? null),
                'id'     => ($by['id_number'] ?? null) ?: ($bc['id_number'] ?? null),
                'pin'    => ($by['kra_pin'] ?? null) ?: ($bc['kra_pin'] ?? null),
            ] : null,
        ];
    }
    return [$cars, $prefill];
}

/* ── The form (add.php and edit.php) ──────────────────────────────────────── */

/** The form's fields, empty. */
function lbtBlank(): array
{
    $d = [
        'car_id' => 0, 'lead_id' => 0, 'client_id' => 0, 'direction' => 'to_buyer',
        'from_name' => '', 'from_id_number' => '', 'from_kra_pin' => '', 'from_phone' => '',
        'to_name' => '', 'to_id_number' => '', 'to_kra_pin' => '', 'to_phone' => '',
        'logbook_serial' => '', 'financier' => '', 'ntsa_reference' => '',
        'fee' => '', 'fee_paid_by' => 'buyer', 'notes' => '',
    ];
    foreach (array_keys(lbtDocs()) as $k) $d[$k] = 0;
    return $d;
}

/** The form's fields, from what was posted. */
function lbtFromPost(array $p): array
{
    $d = lbtBlank();
    foreach (['car_id', 'lead_id', 'client_id'] as $k) $d[$k] = max(0, (int)($p[$k] ?? 0));
    $d['direction'] = array_key_exists((string)($p['direction'] ?? ''), lbtDirections()) ? (string)$p['direction'] : 'to_buyer';
    foreach (['from_name', 'from_id_number', 'from_phone', 'to_name', 'to_id_number', 'to_phone',
              'logbook_serial', 'financier', 'ntsa_reference', 'notes'] as $k) {
        $d[$k] = trim(preg_replace('/[ \t]+/', ' ', (string)($p[$k] ?? '')));
    }
    $d['from_kra_pin'] = strtoupper(preg_replace('/\s+/', '', (string)($p['from_kra_pin'] ?? '')));
    $d['to_kra_pin']   = strtoupper(preg_replace('/\s+/', '', (string)($p['to_kra_pin'] ?? '')));
    $d['fee']          = trim(str_replace([',', ' '], '', (string)($p['fee'] ?? '')));
    $d['fee_paid_by']  = array_key_exists((string)($p['fee_paid_by'] ?? ''), lbtPayers()) ? (string)$p['fee_paid_by'] : 'buyer';
    foreach (array_keys(lbtDocs()) as $k) $d[$k] = !empty($p[$k]) ? 1 : 0;
    return $d;
}

/** What is wrong with the form, as sentences; empty when it can be saved. */
function lbtValidate(PDO $db, array $d, int $exceptId = 0): array
{
    $errors = [];
    if ($d['car_id'] <= 0) {
        $errors[] = 'Choose the car whose logbook is changing hands.';
    } else {
        try {
            $st = $db->prepare("SELECT COUNT(*) FROM cars WHERE id = ?");
            $st->execute([$d['car_id']]);
            if (!(int)$st->fetchColumn()) $errors[] = 'That car is no longer in the system.';
        } catch (\Throwable $e) {}
        if ($open = lbtOpenForCar($db, $d['car_id'], $exceptId)) {
            $errors[] = 'This car already has a logbook transfer under way (' . $open['transfer_number'] . ', '
                      . lbtStatuses()[$open['status']][0] . '). Carry on with that one rather than starting a second.';
        }
    }
    if ($d['from_name'] === '') $errors[] = 'Say whose name the logbook is in now.';
    if ($d['to_name'] === '')   $errors[] = 'Say whose name the logbook is going into.';
    if ($d['from_name'] !== '' && strcasecmp($d['from_name'], $d['to_name']) === 0) {
        $errors[] = 'The current owner and the new owner are the same.';
    }
    foreach (['from_kra_pin' => 'current owner', 'to_kra_pin' => 'new owner'] as $k => $who) {
        if ($d[$k] !== '' && !preg_match('/^[A-Z]\d{9}[A-Z]$/', $d[$k])) {
            $errors[] = "The {$who}'s KRA PIN does not look right: it is a letter, nine digits and a letter, as in A123456789B.";
        }
    }
    if ($d['fee'] !== '' && (!is_numeric($d['fee']) || (float)$d['fee'] < 0)) {
        $errors[] = 'The transfer fee should be an amount in shillings.';
    }
    return $errors;
}

/** The columns and values to write for a form. */
function lbtColumns(array $d): array
{
    $cols = [
        'car_id'         => $d['car_id'],
        'lead_id'        => $d['lead_id'] ?: null,
        'client_id'      => $d['client_id'] ?: null,
        'direction'      => $d['direction'],
        'from_name'      => $d['from_name'],
        'from_id_number' => $d['from_id_number'] ?: null,
        'from_kra_pin'   => $d['from_kra_pin'] ?: null,
        'from_phone'     => $d['from_phone'] ?: null,
        'to_name'        => $d['to_name'],
        'to_id_number'   => $d['to_id_number'] ?: null,
        'to_kra_pin'     => $d['to_kra_pin'] ?: null,
        'to_phone'       => $d['to_phone'] ?: null,
        'logbook_serial' => $d['logbook_serial'] ?: null,
        'financier'      => $d['financier'] ?: null,
        'ntsa_reference' => $d['ntsa_reference'] ?: null,
        'fee'            => $d['fee'] !== '' ? round((float)$d['fee'], 2) : null,
        'fee_paid_by'    => $d['fee_paid_by'],
        'notes'          => $d['notes'] ?: null,
    ];
    foreach (array_keys(lbtDocs()) as $k) $cols[$k] = $d[$k] ? 1 : 0;
    return $cols;
}

} // function_exists('lbtEnsureSchema')
