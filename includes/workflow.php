<?php
/**
 * The workshop's ten-step spine.
 *
 * The workshop is not ten independent modules — it is one job travelling
 * through nine desks and closing on one page:
 *
 *   1 Client → 2 Service Booking → 3 Assessment → 4 Job Card →
 *   5 Parts Needed → 6 Quotation → 7 LPO → 8 Invoice →
 *   9 Vehicle Summary (what the car cost and earned) → 10 Reports
 *
 * Each desk already existed; what did not exist was the handrail between them.
 * Pages linked forward but dropped the identifiers on the way (a "Request
 * parts" button that passed ?job_id= to a page which never read it), so the
 * next clerk retyped what the last one had already captured. This file holds
 * the two things that fix that for every desk at once:
 *
 *   - wfRail()      the visible rail: where this record sits in the nine, and
 *                   one click to the step that comes next, carrying the ids.
 *   - wfContext()   the ids themselves, read once from the record at hand so
 *                   every forward link is built from the same facts.
 *
 * It also owns one schema repair the chain cannot work without; see
 * wfJobAssessmentMigrate() for why.
 */

/* ────────────────────────────────────────────────────────────────────────────
   The assessment_id ambiguity
   ──────────────────────────────────────────────────────────────────────────── */

/**
 * Gives workshop_jobs its own column for a *quick* assessment.
 *
 * `workshop_jobs.assessment_id` was being written and read as two different
 * things. The only writer — modules/jobs/add.php — puts a `car_assessments.id`
 * in it, and modules/issues/* reads it that way. But five readers joined the
 * very same column to `quick_assessments`:
 *
 *     LEFT JOIN workshop_jobs wj ON wj.assessment_id = qa.id
 *
 * in client/my_car.php, client/service_history.php, portal/service_history.php,
 * modules/service_bookings/view.php and modules/quotations/add.php.
 *
 * Both tables number from 1, so the two meanings collide on every low id. A job
 * card raised from detailed assessment #7 would be joined to quick assessment
 * #7 — a different customer's vehicle — and three of those five readers are
 * client-facing service history. The reason nobody has seen it is that no job
 * yet carries an assessment_id at all: the "Create Job Card" button on an
 * assessment has never been used, because until this change the rest of the
 * chain gave nobody a reason to arrive there. Wiring the chain is exactly what
 * would have turned a latent bug into a live one, so the column is split first.
 *
 * `assessment_id` keeps the meaning its only writer gives it (car_assessments),
 * and the quick path gets `quick_assessment_id`. The backfill moves an id
 * across only when it names a quick assessment and does *not* also name a
 * detailed one — an ambiguous id is left alone rather than guessed at, because
 * a blank service history is recoverable and the wrong customer's is not.
 */
function wfJobAssessmentMigrate(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;

    try {
        $have = [];
        foreach ($db->query("SHOW COLUMNS FROM workshop_jobs")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $have[$c['Field']] = true;
        }

        if (!isset($have['quick_assessment_id'])) {
            $db->exec("ALTER TABLE workshop_jobs
                       ADD COLUMN quick_assessment_id INT NULL AFTER assessment_id");

            // Only the unambiguous ones, and only where the vehicle agrees.
            $db->exec("UPDATE workshop_jobs j
                         JOIN quick_assessments q ON q.id = j.assessment_id
                    LEFT JOIN car_assessments  a ON a.id = j.assessment_id
                          SET j.quick_assessment_id = j.assessment_id,
                              j.assessment_id       = NULL
                        WHERE a.id IS NULL
                          AND (j.car_id IS NULL OR q.car_id IS NULL OR q.car_id = j.car_id)");

            try { $db->exec("CREATE INDEX idx_wj_qassess ON workshop_jobs (quick_assessment_id)"); }
            catch (\Throwable $_e) {}
        }

        /* A job card raised from a service booking had nowhere to record which
           booking it came from. The booking page therefore had to guess, by
           looking for a quick assessment against the booking and then a job
           against that assessment — a two-hop path that is empty for every job
           raised the ordinary way, which is why a booking almost never showed
           its job card even when one existed. One column replaces the guess. */
        if (!isset($have['booking_id'])) {
            $db->exec("ALTER TABLE workshop_jobs
                       ADD COLUMN booking_id INT NULL AFTER car_id");
            try { $db->exec("CREATE INDEX idx_wj_booking ON workshop_jobs (booking_id)"); }
            catch (\Throwable $_e) {}
        }
    } catch (\Throwable $e) {
        // A restricted database user must not bring the workshop down over a
        // column it cannot add; the pages still read what is already there.
        error_log('wfJobAssessmentMigrate: ' . $e->getMessage());
    }
}

/* ────────────────────────────────────────────────────────────────────────────
   The steps
   ──────────────────────────────────────────────────────────────────────────── */

/**
 * The nine steps, in order, as the workshop names them.
 *
 * 'key'    matches the permission module, so a step the user cannot reach is
 *          shown as plain text rather than a link they will be refused at.
 * 'needs'  the context keys a forward link must have before it is worth
 *          offering — there is no point inviting someone to raise a quotation
 *          for a vehicle we cannot name.
 */
function wfSteps(): array
{
    return [
        ['n' => 1, 'key' => 'clients',          'short' => 'Client',    'label' => 'Client',
         'icon' => 'fa-user-group',           'needs' => []],
        ['n' => 2, 'key' => 'service_bookings', 'short' => 'Booking',   'label' => 'Service Booking',
         'icon' => 'fa-calendar-check',       'needs' => []],
        ['n' => 3, 'key' => 'assessments',      'short' => 'Assessment','label' => 'Assessment',
         'icon' => 'fa-clipboard-check',      'needs' => [], 'needs_any' => ['booking_id', 'car_id', 'client_id']],
        ['n' => 4, 'key' => 'jobs',             'short' => 'Job Card',  'label' => 'Job Card',
         'icon' => 'fa-screwdriver-wrench',   'needs' => ['car_id']],
        ['n' => 5, 'key' => 'parts_requests',   'short' => 'Parts',     'label' => 'Parts Needed',
         'icon' => 'fa-gears',                'needs' => [], 'needs_any' => ['job_id', 'car_id', 'assessment_id', 'quick_assessment_id']],
        ['n' => 6, 'key' => 'quotations',       'short' => 'Quotation', 'label' => 'Quotation',
         'icon' => 'fa-file-invoice',         'needs' => [], 'needs_any' => ['parts_request_id', 'job_id', 'car_id', 'booking_id', 'client_id']],
        ['n' => 7, 'key' => 'lpo',              'short' => 'LPO',       'label' => 'Purchase Order',
         'icon' => 'fa-truck-ramp-box',       'needs' => [], 'needs_any' => ['parts_request_id', 'quotation_id', 'job_id', 'supplier_id']],
        ['n' => 8, 'key' => 'invoices',         'short' => 'Invoice',   'label' => 'Invoice',
         'icon' => 'fa-receipt',              'needs' => [], 'needs_any' => ['quotation_id', 'job_id', 'car_id', 'client_id']],
        /* The car's file closed on one page: its LPOs as expenses, its
           invoices as income, and the profit (modules/workshop/vehicle_summary.php). */
        ['n' => 9, 'key' => 'summary',          'short' => 'Summary',   'label' => 'Vehicle Summary Report',
         'icon' => 'fa-file-contract',        'needs' => [],
         'needs_any' => ['booking_id', 'quick_assessment_id', 'job_id', 'parts_request_id', 'quotation_id', 'invoice_id', 'car_id']],
        ['n' => 10, 'key' => 'reports',         'short' => 'Reports',   'label' => 'Reports',
         'icon' => 'fa-chart-column',         'needs' => []],
    ];
}

/** The step number a module sits at, or 0 for a page outside the chain. */
function wfStepOf(string $moduleKey): int
{
    foreach (wfSteps() as $s) if ($s['key'] === $moduleKey) return $s['n'];
    return 0;
}

/**
 * Normalises the ids a page knows about into the handful the chain cares about.
 *
 * Every page holds these under its own column names — a booking calls the
 * vehicle `car_id`, a quotation calls the customer `client_id`, a parts request
 * calls itself `request_number`. Passing the row through here once means the
 * forward links are built from one shape, so a link cannot quietly carry the
 * wrong key.
 *
 * Only positive integers survive. A 0 or a null would otherwise travel down the
 * chain as `?car_id=0` and prefill a page with a vehicle that does not exist.
 */
function wfContext(array $ids): array
{
    $out = [];
    foreach (['client_id', 'car_id', 'booking_id', 'assessment_id',
              'quick_assessment_id', 'job_id', 'parts_request_id',
              'quotation_id', 'supplier_id', 'lpo_id', 'invoice_id'] as $k) {
        $v = (int)($ids[$k] ?? 0);
        if ($v > 0) $out[$k] = $v;
    }
    return $out;
}

/**
 * Where step $n starts, given what we know, and what to carry there.
 *
 * Returns null when the step cannot usefully be started from here — either the
 * user has no write access to it, or the context is missing something the
 * target page needs to be worth opening.
 */
function wfStepUrl(int $n, array $ctx): ?string
{
    $step = null;
    foreach (wfSteps() as $s) if ($s['n'] === $n) { $step = $s; break; }
    if (!$step) return null;

    // Reports is a destination, not something you create: the workshop's own
    // reports, which live in the workshop, opened on the Vehicle Summaries of
    // every CS car for whoever may see the workshop's money.
    if ($step['key'] === 'reports') {
        if (!(canAccess('reports') && canAccess('jobs'))) return null;
        return BASE_URL . '/modules/workshop/reports.php' . (canAccess('invoices') ? '?report=vehicles' : '');
    }
    // The Vehicle Summary is not created either: it is read from what the
    // visit already holds. Every id known travels; the page follows the most
    // specific one up to the booking (see vsResolve()).
    if ($step['key'] === 'summary') {
        if (!(canAccess('jobs') && canAccess('invoices'))) return null;
        $qs = [];
        foreach (['booking_id', 'quick_assessment_id', 'job_id', 'parts_request_id', 'quotation_id', 'invoice_id', 'car_id'] as $k) {
            if (!empty($ctx[$k])) $qs[$k === 'quick_assessment_id' ? 'cs_id' : $k] = $ctx[$k];
        }
        return $qs ? BASE_URL . '/modules/workshop/vehicle_summary.php?' . http_build_query($qs) : null;
    }
    if (!canWrite($step['key'])) return null;

    foreach ($step['needs'] as $need) {
        if (empty($ctx[$need])) return null;
    }
    if (!empty($step['needs_any'])) {
        $anyOk = false;
        foreach ($step['needs_any'] as $need) {
            if (!empty($ctx[$need])) { $anyOk = true; break; }
        }
        if (!$anyOk) return null;
    }

    // Which of the context ids each step's add page actually reads. Listing them
    // here rather than passing everything keeps a stray id from being silently
    // ignored — if a key is in this list, the target page honours it.
    $carry = [
        'clients'          => [],
        'service_bookings' => ['client_id', 'car_id'],
        'assessments'      => ['car_id', 'booking_id', 'client_id'],
        'jobs'             => ['car_id', 'assessment_id', 'quick_assessment_id', 'booking_id'],
        'parts_requests'   => ['job_id', 'car_id', 'assessment_id', 'quick_assessment_id'],
        'quotations'       => ['job_id', 'car_id', 'client_id', 'booking_id', 'parts_request_id'],
        /* The quotation travels too. "Next: Purchase Order" on a quotation is
           the workshop saying "order what we just quoted" -- and until the id
           came with it the order opened blank, so the whole quotation had to
           be typed in again by hand against the one it was copied from. */
        'lpo'              => ['parts_request_id', 'quotation_id', 'job_id', 'supplier_id'],
        'invoices'         => ['quotation_id', 'job_id', 'car_id', 'client_id'],
    ][$step['key']] ?? [];

    $qs = [];
    foreach ($carry as $k) {
        if (!empty($ctx[$k])) {
            // The quotation and LPO pages have called a parts request `from_qr`
            // since before it had a name; keep their spelling.
            $param = ($k === 'parts_request_id' && in_array($step['key'], ['quotations', 'lpo'], true))
                   ? 'from_qr' : $k;
            $qs[$param] = $ctx[$k];
        }
    }

    $dir = $step['key'] === 'clients' ? 'clients' : $step['key'];
    return BASE_URL . '/modules/' . $dir . '/add.php'
         . ($qs ? '?' . http_build_query($qs) : '');
}

/* ────────────────────────────────────────────────────────────────────────────
   Carrying the customer forward
   ──────────────────────────────────────────────────────────────────────────── */

/** A Y-m-d date from a form, or null if it is not one. */
function wfValidDate(?string $s): ?string
{
    $s = trim((string)$s);
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $s);
    return ($d && $d->format('Y-m-d') === $s) ? $s : null;
}

/**
 * Who the work is for, worked out from whatever the page was handed.
 *
 * A job card, a parts request or a vehicle does not carry the customer's name
 * and number on itself; the booking does, and the client record does. Pages
 * further down the chain (quotation, invoice) used to look only at what was in
 * their own link, so a quotation raised from a job card opened with no client
 * selected, and an invoice took the customer from the vehicle's "owner" fields,
 * which are empty for almost every client car. The client then had to be found
 * again by hand, and a quotation was saved without a phone number on it.
 *
 * Checked in order, first answer wins:
 *   the client named outright → the quotation's client → the booking's client
 *   → the job's booking → the vehicle's client.
 * Each is read from the database, so a link cannot put one client's details on
 * another client's paperwork.
 *
 * @param array $ids  any of client_id, quotation_id, booking_id, job_id, car_id
 * @return array{client_id:int, name:string, phone:string, email:string, kra:string, source:string}
 */
function wfResolveParty(PDO $db, array $ids): array
{
    $none = ['client_id' => 0, 'name' => '', 'phone' => '', 'email' => '', 'kra' => '', 'source' => ''];
    $one  = function (string $sql, int $id) use ($db) {
        if ($id <= 0) return null;
        try { $st = $db->prepare($sql); $st->execute([$id]); return $st->fetch(PDO::FETCH_ASSOC) ?: null; }
        catch (\Throwable $e) { return null; }
    };

    $clientId = (int)($ids['client_id'] ?? 0);
    $source   = $clientId ? 'client' : '';
    $booking  = null;

    if (!$clientId && ($q = $one("SELECT client_id FROM quotations WHERE id = ?", (int)($ids['quotation_id'] ?? 0)))) {
        $clientId = (int)$q['client_id']; $source = 'quotation';
    }
    $bookingId = (int)($ids['booking_id'] ?? 0);
    if (!$bookingId && ($j = $one("SELECT booking_id, car_id FROM workshop_jobs WHERE id = ?", (int)($ids['job_id'] ?? 0)))) {
        $bookingId = (int)($j['booking_id'] ?? 0);
        if (empty($ids['car_id'])) $ids['car_id'] = (int)$j['car_id'];
    }
    if ($bookingId) {
        $booking = $one("SELECT client_id, client_name, client_phone, client_email FROM service_bookings WHERE id = ?", $bookingId);
        if (!$clientId && $booking && $booking['client_id']) { $clientId = (int)$booking['client_id']; $source = 'booking'; }
    }
    if (!$clientId && ($c = $one("SELECT COALESCE(NULLIF(client_id, 0), NULLIF(service_client_id, 0)) AS cid FROM cars WHERE id = ?", (int)($ids['car_id'] ?? 0)))) {
        $clientId = (int)$c['cid']; $source = $clientId ? 'vehicle' : '';
    }

    // SELECT *: kra_pin arrived by migration and may not exist on every install,
    // and naming it would turn a missing column into "no client at all".
    if ($clientId && ($cl = $one("SELECT * FROM clients WHERE id = ?", $clientId))) {
        return ['client_id' => (int)$cl['id'], 'name' => (string)$cl['name'], 'phone' => (string)($cl['phone'] ?? ''),
                'email' => (string)($cl['email'] ?? ''), 'kra' => (string)($cl['kra_pin'] ?? ''), 'source' => $source];
    }
    // A walk-in booking with no client record still has a name and a number.
    if ($booking && trim((string)$booking['client_name']) !== '') {
        return ['client_id' => 0, 'name' => (string)$booking['client_name'], 'phone' => (string)($booking['client_phone'] ?? ''),
                'email' => (string)($booking['client_email'] ?? ''), 'kra' => '', 'source' => 'booking'];
    }
    return $none;
}

/* ────────────────────────────────────────────────────────────────────────────
   The rail
   ──────────────────────────────────────────────────────────────────────────── */

/**
 * Renders the ten-step rail with step $current marked, and the next step
 * offered as a button carrying $ctx.
 *
 * Steps behind the current one are shown as done, the current one is lit, and
 * those ahead are dimmed but still clickable where the context allows it —
 * a workshop does not always run in a straight line, and a quotation sometimes
 * has to be raised before the parts are in.
 *
 * $current is a step number from wfStepOf(); 0 draws the rail with nothing lit.
 *
 * $hooks lets a page take over a step: [stepNumber => 'html attributes'].
 * A hooked step is drawn as a link carrying those attributes instead of a URL
 * (e.g. one that opens a modal), and it is always offered as "Next" when it is
 * the nearest step ahead -- the booking page uses it so Next opens the
 * assessment picker instead of skipping ahead to Parts.
 *
 * $showNext can be set to false on an unsaved creation form so steps ahead
 * aren't offered as a "Next:" skip before the current record exists.
 */
function wfRail(int $current, array $ctx = [], ?string $nextLabel = null, array $hooks = [], bool $showNext = true): void
{
    $steps = wfSteps();
    ?>
    <nav class="wf-rail" aria-label="Workshop process">
        <ol class="wf-rail-steps">
            <?php foreach ($steps as $s):
                $state = $s['n'] < $current ? 'done' : ($s['n'] === $current ? 'now' : 'next');
                $hook  = ($s['n'] !== $current) ? ($hooks[$s['n']] ?? null) : null;
                if (!$showNext && $s['n'] > $current && !$hook) {
                    $url = null;
                } else {
                    $url = $hook ? '#' : ($s['n'] === $current ? null : wfStepUrl($s['n'], $ctx));
                }
                if ($s['n'] === 1 && $s['n'] < $current && !empty($ctx['client_id']) && canAccess('clients')) {
                    $url = BASE_URL . '/modules/clients/view.php?id=' . (int)$ctx['client_id'];
                } elseif ($s['n'] === 2 && $s['n'] < $current && !empty($ctx['booking_id']) && canAccess('service_bookings')) {
                    $url = BASE_URL . '/modules/service_bookings/view.php?id=' . (int)$ctx['booking_id'];
                } elseif ($s['n'] === 3 && $s['n'] < $current && !empty($ctx['assessment_id']) && canAccess('assessments')) {
                    $url = BASE_URL . '/modules/assessments/view.php?id=' . (int)$ctx['assessment_id'];
                } elseif ($s['n'] === 4 && $s['n'] < $current && !empty($ctx['job_id']) && canAccess('jobs')) {
                    $url = BASE_URL . '/modules/jobs/view.php?id=' . (int)$ctx['job_id'];
                } elseif ($s['n'] === 5 && $s['n'] < $current && !empty($ctx['parts_request_id']) && canAccess('parts_requests')) {
                    $url = BASE_URL . '/modules/parts_requests/view.php?id=' . (int)$ctx['parts_request_id'];
                } elseif ($s['n'] === 6 && $s['n'] < $current && !empty($ctx['quotation_id']) && canAccess('quotations')) {
                    $url = BASE_URL . '/modules/quotations/view.php?id=' . (int)$ctx['quotation_id'];
                } elseif ($s['n'] === 7 && $s['n'] < $current && !empty($ctx['lpo_id']) && canAccess('lpo')) {
                    $url = BASE_URL . '/modules/lpo/view.php?id=' . (int)$ctx['lpo_id'];
                } elseif ($s['n'] === 8 && $s['n'] < $current && !empty($ctx['invoice_id']) && canAccess('invoices')) {
                    $url = BASE_URL . '/modules/invoices/view.php?id=' . (int)$ctx['invoice_id'];
                }
                $tag   = $url ? 'a' : 'span';
            ?>
            <li class="wf-step is-<?= $state ?>">
                <<?= $tag ?><?= $url ? ' href="' . e($url) . '"' : '' ?><?= $hook ? ' ' . $hook : '' ?>
                   class="wf-step-in"
                   title="<?= e('Step ' . $s['n'] . ' — ' . $s['label']) ?>"
                   <?= $s['n'] === $current ? 'aria-current="step"' : '' ?>>
                    <span class="wf-step-dot"><?php if ($state === 'done'): ?><i class="fa fa-check"></i><?php else: ?><?= $s['n'] ?><?php endif; ?></span>
                    <span class="wf-step-label"><?= e($s['short']) ?></span>
                </<?= $tag ?>>
            </li>
            <?php endforeach; ?>
        </ol>
        <?php
        // The one thing most likely to be wanted next. Offered only when the
        // context can actually fill it in.
        $nextUrl = null; $nextStep = null; $nextHook = null;
        if ($showNext) {
            for ($n = $current + 1; $n <= count($steps); $n++) {
                $nextHook = $hooks[$n] ?? null;
                if ($nextHook || ($u = wfStepUrl($n, $ctx))) {
                    $nextUrl = $nextHook ? '#' : $u;
                    foreach ($steps as $s) if ($s['n'] === $n) $nextStep = $s;
                    break;
                }
            }
        }
        if ($nextUrl && $nextStep): ?>
        <a href="<?= e($nextUrl) ?>" class="wf-rail-next"<?= $nextHook ? ' ' . $nextHook : '' ?>>
            <i class="fa <?= e($nextStep['icon']) ?>"></i>
            <span><?= e($nextLabel ?: 'Next: ' . $nextStep['label']) ?></span>
            <i class="fa fa-arrow-right wf-rail-arrow"></i>
        </a>
        <?php endif; ?>
    </nav>
    <?php
}
