<?php
require_once __DIR__ . '/../../includes/functions.php';
requireLogin();
canWrite('crm') || redirect(BASE_URL . '/index.php');

$pageTitle = 'New Lead';
$db     = getDB();
$errors = [];

$stages  = ['hot','lukewarm','cold','lost','reserved','delivered'];
$sources = ['walk_in','referral','facebook','instagram','website','phone_call','whatsapp','other'];
$sourceLabels = [
    'walk_in'    => 'Walk-in',    'referral'   => 'Referral',
    'facebook'   => 'Facebook',   'instagram'  => 'Instagram',
    'website'    => 'Website',    'phone_call' => 'Phone Call',
    'whatsapp'   => 'WhatsApp',   'other'      => 'Other',
];

$salesUsers = $db->query("SELECT id, name FROM users WHERE status='active' ORDER BY name")->fetchAll();

// One customer, one lead: a phone number or email already on the books is
// refused, with no "save anyway". See _dupes.php.
require_once __DIR__ . '/_dupes.php';
$dupLead = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $name       = trim($_POST['name']          ?? '');
    $phone      = trim($_POST['phone']         ?? '') ?: null;
    $email      = trim($_POST['email']         ?? '') ?: null;
    $source     = $_POST['source']             ?? 'walk_in';
    $interestedIn = trim($_POST['interested_in'] ?? '') ?: null;
    $budget     = $_POST['budget']             ?? '';
    $budget     = $budget !== '' ? (float)$budget : null;
    $stage      = in_array($_POST['stage'] ?? '', $stages) ? $_POST['stage'] : 'hot';
    $assignedTo = (int)($_POST['assigned_to'] ?? 0) ?: null;
    $notes      = trim($_POST['notes']         ?? '') ?: null;
    $followUp   = trim($_POST['follow_up_date'] ?? '') ?: null;
    $campaign   = trim($_POST['campaign']       ?? '') ?: null;

    if (!$name) $errors[] = 'Lead name is required.';
    if (!in_array($source, $sources)) $errors[] = 'Invalid source.';

    // ── The same customer is never entered twice ──────────────────────────
    if (empty($errors)) {
        $dupLead = crmFindDuplicateLead($db, $phone, $email);
    }

    // ── Save ──────────────────────────────────────────────────────────────
    if (empty($errors) && !$dupLead) {
        try {
            $db->prepare("
                INSERT INTO crm_leads
                    (name, phone, email, source, campaign, interested_in, budget, stage, assigned_to, notes, follow_up_date)
                VALUES (?,?,?,?,?,?,?,?,?,?,?)
            ")->execute([$name,$phone,$email,$source,$campaign,$interestedIn,$budget,$stage,$assignedTo,$notes,$followUp]);

            $newId = (int)$db->lastInsertId();
            logActivity('create','crm_leads',$newId,"New lead: $name");
            // Who typed it in: what the Customer Relations lead target counts.
            require_once __DIR__ . '/_compliance.php';
            crmcStampCreatedBy($db, $newId);

            require_once __DIR__ . '/../../includes/notifications.php';

            // Notify assigned staff
            if ($assignedTo) {
                createNotification((int)$assignedTo, 'info',
                    "Lead Assigned: {$name}",
                    "New lead from " . ($sourceLabels[$source] ?? $source) . ($interestedIn ? " — {$interestedIn}" : ''),
                    BASE_URL . '/modules/crm/view_lead.php?id=' . $newId
                );
            }

            // Notify managers about new lead
            notifyRoles(['admin','sales_manager'], 'info',
                "New Lead: {$name}",
                ($sourceLabels[$source] ?? $source) . ($interestedIn ? " — {$interestedIn}" : ''),
                BASE_URL . '/modules/crm/view_lead.php?id=' . $newId
            );

            setFlash('success', "Lead '{$name}' added successfully.");
            redirect(BASE_URL . '/modules/crm/view_lead.php?id=' . $newId);
        } catch (\Throwable $e) {
            $errors[] = 'Database error: ' . $e->getMessage();
        }
    }
}

$stageLabels = [
    'hot' => 'Hot', 'lukewarm' => 'Lukewarm', 'cold' => 'Cold',
    'lost' => 'Lost', 'reserved' => 'Reserved', 'delivered' => 'Delivered',
];

include __DIR__ . '/../../includes/header.php';
?>

<div class="d-flex justify-content-between align-items-center mb-3">
    <h5 class="mb-0"><i class="fa fa-user-plus me-2 text-primary"></i>New Lead</h5>
    <a href="index.php" class="btn btn-sm btn-outline-secondary"><i class="fa fa-arrow-left me-1"></i>Back</a>
</div>

<?php if ($errors): ?>
<div class="alert alert-danger"><ul class="mb-0"><?php foreach ($errors as $err) echo '<li>'.e($err).'</li>'; ?></ul></div>
<?php endif; ?>

<?php if ($dupLead): ?>
<!-- ── Refused: the customer is already in the system ─────────────────── -->
<?php // An agent can only open their own leads, as everywhere in the CRM.
      $canOpenDup = authRole() !== 'customer_relations' || (int)$dupLead['assigned_to'] === (int)(authUser()['id'] ?? 0); ?>
<div class="dup-block" id="dupWarning" role="alert">
    <span class="dup-block-ico"><i class="fa fa-user-shield" aria-hidden="true"></i></span>
    <div class="dup-block-main">
        <strong>This customer is already in the system</strong>
        <p>A lead with the same <?= $dupLead['matched'] === 'email' ? 'email address' : 'phone number' ?> exists, so a second one cannot be added.
           Carry on with the lead that is there: log the visit or call on it and update what has changed.</p>
        <div class="dup-block-lead">
            <span class="dup-av"><?= e(mb_strtoupper(mb_substr(trim((string)$dupLead['name']), 0, 1)) ?: '?') ?></span>
            <span class="dup-who">
                <b><?= e($dupLead['name']) ?></b>
                <em><?= e(implode(' · ', array_filter([
                        $dupLead['phone'] ?? '', $dupLead['email'] ?? '',
                        ucwords(str_replace('_', ' ', (string)$dupLead['stage'])),
                        $dupLead['assigned_name'] ? 'with ' . $dupLead['assigned_name'] : 'unassigned',
                        'added ' . date('j M Y', strtotime((string)$dupLead['created_at'])),
                    ]))) ?></em>
            </span>
            <?php if ($canOpenDup): ?>
            <a class="btn btn-sm btn-primary" href="view_lead.php?id=<?= (int)$dupLead['id'] ?>" target="_top"><i class="fa fa-arrow-right me-1"></i>Open that lead</a>
            <?php else: ?>
            <span class="dup-note">It belongs to another agent. Ask them, or a manager, to pick it up.</span>
            <?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<div class="card">
    <div class="card-body">
        <form method="POST" id="addLeadForm">
            <div class="row g-3">

                <div class="col-md-6">
                    <label class="form-label fw-semibold">Full Name <span class="text-danger">*</span></label>
                    <input type="text" name="name" id="leadName" class="form-control" required
                           value="<?= e($_POST['name'] ?? '') ?>" placeholder="Prospective buyer name"
                           autocomplete="off">
                    <div id="nameDupHint" class="form-text text-warning fw-semibold" style="display:none">
                        <i class="fa fa-triangle-exclamation me-1"></i>
                        <span></span>
                    </div>
                </div>

                <div class="col-md-3">
                    <label class="form-label fw-semibold">Phone</label>
                    <input type="text" name="phone" id="leadPhone" class="form-control"
                           value="<?= e($_POST['phone'] ?? '') ?>" placeholder="+254 7xx xxx xxx"
                           autocomplete="off">
                    <div id="phoneDupHint" class="form-text text-warning fw-semibold" style="display:none">
                        <i class="fa fa-triangle-exclamation me-1"></i>
                        <span></span>
                    </div>
                </div>

                <div class="col-md-3">
                    <label class="form-label fw-semibold">Email</label>
                    <input type="email" name="email" id="leadEmail" class="form-control"
                           value="<?= e($_POST['email'] ?? '') ?>"
                           autocomplete="off">
                    <div id="emailDupHint" class="form-text text-warning fw-semibold" style="display:none">
                        <i class="fa fa-triangle-exclamation me-1"></i>
                        <span></span>
                    </div>
                </div>

                <div class="col-md-3">
                    <label class="form-label fw-semibold">Lead Source <span class="text-danger">*</span></label>
                    <select name="source" class="form-select" required>
                        <?php foreach ($sourceLabels as $k => $lbl): ?>
                        <option value="<?= $k ?>" <?= (($_POST['source'] ?? 'walk_in') === $k) ? 'selected' : '' ?>><?= $lbl ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-3">
                    <label class="form-label fw-semibold">Campaign / Ad</label>
                    <input type="text" name="campaign" class="form-control"
                           value="<?= e($_POST['campaign'] ?? '') ?>"
                           placeholder="e.g. Facebook Summer Ad, Google Q4…">
                    <div class="form-text">Optional — tracks which campaign brought this lead</div>
                </div>

                <div class="col-md-3">
                    <label class="form-label fw-semibold">Initial Stage</label>
                    <select name="stage" class="form-select">
                        <?php foreach ($stageLabels as $k => $lbl): ?>
                        <option value="<?= $k ?>" <?= (($_POST['stage'] ?? 'hot') === $k) ? 'selected' : '' ?>><?= $lbl ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-3">
                    <label class="form-label fw-semibold">Assigned To</label>
                    <select name="assigned_to" class="form-select select2">
                        <option value="">— Unassigned —</option>
                        <?php foreach ($salesUsers as $u): ?>
                        <option value="<?= $u['id'] ?>" <?= (int)($_POST['assigned_to'] ?? 0) === (int)$u['id'] ? 'selected' : '' ?>><?= e($u['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="col-md-8">
                    <label class="form-label fw-semibold">Interested In</label>
                    <input type="text" name="interested_in" class="form-control"
                           value="<?= e($_POST['interested_in'] ?? '') ?>"
                           placeholder="e.g. Toyota Land Cruiser V8, budget SUV, automatic…">
                </div>

                <div class="col-md-2">
                    <label class="form-label fw-semibold">Budget (KES)</label>
                    <input type="number" name="budget" class="form-control" min="0" step="1000"
                           value="<?= e($_POST['budget'] ?? '') ?>" placeholder="0">
                </div>

                <div class="col-md-2">
                    <label class="form-label fw-semibold">Follow-up Date</label>
                    <input type="date" name="follow_up_date" class="form-control"
                           value="<?= e($_POST['follow_up_date'] ?? '') ?>">
                </div>

                <div class="col-12">
                    <label class="form-label fw-semibold">Notes</label>
                    <textarea name="notes" class="form-control" rows="3"
                              placeholder="Any additional context about this lead…"><?= e($_POST['notes'] ?? '') ?></textarea>
                </div>

                <div class="col-12">
                    <button type="submit" class="btn btn-primary" id="mainSaveBtn">
                        <i class="fa fa-save me-1"></i>Save Lead
                    </button>
                    <span class="ms-2 text-danger small fw-semibold" id="dupBlockNote" style="display:none">
                        <i class="fa fa-ban me-1"></i>This phone or email is already on a lead
                    </span>
                    <a href="index.php" class="btn btn-outline-secondary ms-2">Cancel</a>
                </div>
            </div>
        </form>
    </div>
</div>

<!-- Duplicate check as you type: a phone number or email already on a lead
     stops the save (the server refuses it too); a matching name only warns,
     because two different people can share one. -->
<script>
(function () {
    var apiUrl = '<?= BASE_URL ?>/modules/crm/api/check_duplicate.php';
    var save   = document.getElementById('mainSaveBtn');
    var note   = document.getElementById('dupBlockNote');
    var block  = { phone: false, email: false };
    var timers = {};

    function esc(s) {
        return String(s == null ? '' : s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }
    function refresh() {
        var b = block.phone || block.email;
        if (save) save.disabled = b;
        if (note) note.style.display = b ? '' : 'none';
    }
    function show(hintId, html, bad) {
        var el = document.getElementById(hintId);
        if (!el) return;
        if (!html) { el.style.display = 'none'; return; }
        el.querySelector('span').innerHTML = html;
        el.classList.toggle('text-danger', !!bad);
        el.classList.toggle('text-warning', !bad);
        el.style.display = '';
    }
    function check(field, value, hintId) {
        clearTimeout(timers[field]);
        if (!value || value.length < 3) {
            show(hintId, '');
            if (field in block) { block[field] = false; refresh(); }
            return;
        }
        timers[field] = setTimeout(function () {
            fetch(apiUrl + '?' + field + '=' + encodeURIComponent(value), { credentials: 'same-origin' })
                .then(function (r) { return r.json(); })
                .then(function (d) {
                    var list = (d.duplicates || []).filter(function (m) { return m.matched === field; });
                    if (field === 'name') {
                        show(hintId, list.length
                            ? 'A lead called <strong>' + esc(list[0].name) + '</strong> exists already. Carry on if this is a different person.'
                            : '', false);
                        return;
                    }
                    block[field] = list.length > 0;
                    show(hintId, list.length
                        ? 'Already in the system: <a href="<?= BASE_URL ?>/modules/crm/view_lead.php?id=' + (+list[0].id) + '" target="_top"><strong>'
                          + esc(list[0].name) + '</strong></a> (' + esc(list[0].stage) + '). A second lead cannot be added.'
                        : '', true);
                    refresh();
                })
                .catch(function () {});
        }, 400);
    }
    [['leadPhone', 'phone', 'phoneDupHint'], ['leadEmail', 'email', 'emailDupHint'], ['leadName', 'name', 'nameDupHint']]
        .forEach(function (f) {
            var el = document.getElementById(f[0]);
            if (!el) return;
            var run = function () { check(f[1], el.value.trim(), f[2]); };
            el.addEventListener('input', run);
            el.addEventListener('blur', run);
            if (el.value.trim()) run();
        });
}());
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
