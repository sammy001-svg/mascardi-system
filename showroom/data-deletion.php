<?php
/**
 * Public data-deletion page — no auth required.
 *
 * This is the address Meta is given as the app's "Data deletion instructions
 * URL", so two things about it are not negotiable: it has to open for somebody
 * who has never logged in and never will, and it has to be true. A page that
 * promises deletion the business does not actually perform is worse than no
 * page at all.
 *
 * It does more than instruct. A request typed here is filed in the same inbox
 * as every other message from the website, which is the one an administrator
 * already opens — a dedicated table would have meant a second inbox nobody
 * remembers, and a deletion request rotting unseen is the failure mode worth
 * designing against.
 *
 * It deliberately does NOT create a CRM lead. Every other public form here
 * does, because every other public form is somebody showing interest. A person
 * asking to be forgotten is the exact opposite, and turning that into a
 * follow-up call for the sales team would be a small betrayal.
 */
require_once __DIR__ . '/../includes/functions.php';

$db = getDB();

$__companyName  = getSetting('company_name',    'Mascardi Showroom');
$__companyPhone = getSetting('company_phone',   '');
$__companyEmail = getSetting('company_email',   '');
$__whatsapp     = getSetting('whatsapp_number', $__companyPhone);
$__address      = getSetting('company_address', '');
$__waClean      = preg_replace('/[^0-9]/', '', $__whatsapp);
/* Two addresses, and they are not interchangeable.
   The one printed on the page has to be one the business publishes anyway --
   admin_email is frequently somebody's own inbox, and putting it on a page
   search engines are invited to index is a leak dressed up as helpfulness.
   The one the alert is sent to is the opposite: it wants to be whichever
   address is actually watched. */
$__publicEmail = trim((string)($__companyEmail ?: getSetting('admin_email', '')));
$__alertEmail  = trim((string)getSetting('admin_email', $__companyEmail));

$success = false;
$ref     = '';
$errors  = [];
$d = ['name' => '', 'phone' => '', 'email' => '', 'scope' => 'all', 'message' => ''];

/** What a requester may ask to have removed, and how each reads back. */
const DEL_SCOPES = [
    'all'      => 'Everything you hold about me',
    'whatsapp' => 'Only my WhatsApp conversation and its attachments',
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($d as $k => $_) $d[$k] = trim((string)($_POST[$k] ?? ''));
    if (!isset(DEL_SCOPES[$d['scope']])) $d['scope'] = 'all';

    require_once __DIR__ . '/../includes/sms.php';

    $phone = smsNormalizePhone($d['phone']);
    if ($d['name'] === '')  $errors[] = 'Please tell us your name.';
    if ($d['phone'] === '') {
        // The WhatsApp number is the only thing that ties a conversation to a
        // person here, so a request without one cannot be acted on at all.
        $errors[] = 'Your WhatsApp number is required — it is how we find what to delete.';
    } elseif ($phone === '') {
        $errors[] = 'That phone number does not look right. Please check it.';
    }
    if ($d['email'] !== '' && !filter_var($d['email'], FILTER_VALIDATE_EMAIL)) {
        $errors[] = 'Please enter a valid email address, or leave it blank.';
    }

    if (!$errors) {
        try {
            require_once __DIR__ . '/_leads_bootstrap.php';
            showroomLeadsMigrate($db);

            /* A light limit. Each request wakes several members of staff, and
               the form is the kind of thing that gets hammered by a script
               precisely because it looks official. Counted against the number
               given, falling back to the caller's address when none resolves. */
            $who = $phone !== '' ? $phone : ($_SERVER['REMOTE_ADDR'] ?? '');
            $recent = $db->prepare("SELECT COUNT(*) FROM contact_messages
                                     WHERE subject = 'Data deletion request'
                                       AND (phone = ? OR message LIKE ?)
                                       AND created_at > DATE_SUB(NOW(), INTERVAL 1 HOUR)");
            $recent->execute([$phone, '%' . $who . '%']);
            if ((int)$recent->fetchColumn() >= 3) {
                $errors[] = 'We already have a request from this number in the last hour. '
                          . 'It is being dealt with — there is no need to send another.';
            }
        } catch (\Throwable $e) {
            error_log('data-deletion rate check: ' . $e->getMessage());
        }
    }

    if (!$errors) {
        $saved = false;
        try {
            /* Written as a message rather than a row of flags, because the
               person who acts on it needs the sentence, not a code. */
            $body = "DATA DELETION REQUEST\n\n"
                  . 'Asked for: ' . DEL_SCOPES[$d['scope']] . "\n"
                  . 'WhatsApp number: ' . $phone . "\n"
                  . ($d['email'] !== '' ? 'Email: ' . $d['email'] . "\n" : '')
                  . 'Received from: ' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown') . "\n"
                  . ($d['message'] !== '' ? "\nThey added:\n" . $d['message'] . "\n" : '')
                  . "\nTo action: remove the WhatsApp conversation and its uploaded files, "
                  . "the website enquiry records, and the marketing contact details for this "
                  . "number. Keep only what a completed sale or payment legally requires, and "
                  . "tell them which of those you kept and why.";

            $db->prepare("INSERT INTO contact_messages
                            (name, phone, email, subject, message, status, created_at)
                          VALUES (?,?,?,'Data deletion request',?, 'new', NOW())")
               ->execute([$d['name'], $phone ?: null, $d['email'] ?: null, $body]);

            $id  = (int)$db->lastInsertId();
            $ref = 'DEL-' . str_pad((string)$id, 5, '0', STR_PAD_LEFT);
            $saved = $id > 0;

            /* Narrower than the usual new-lead fan-out. A deletion request is
               an administrative obligation, not an opportunity, so it goes to
               the people who have to answer for it and not to the sales floor. */
            try {
                require_once __DIR__ . '/../includes/notifications.php';
                notifyRoles(
                    ['super_admin', 'admin', 'general_manager', 'customer_relations'],
                    'warning',
                    'Data deletion request — ' . $ref,
                    $d['name'] . ' · ' . $phone . ' — ' . DEL_SCOPES[$d['scope']],
                    BASE_URL . '/modules/showroom/messages.php?id=' . $id
                );
            } catch (\Throwable $e) { error_log('data-deletion notify: ' . $e->getMessage()); }

            try {
                require_once __DIR__ . '/../includes/mailer.php';
                if ($__alertEmail) {
                    sendMail(
                        $__alertEmail, $__companyName,
                        'Data deletion request ' . $ref . ' — ' . $d['name'],
                        '<p><strong>' . e($d['name']) . '</strong> has asked us to delete their data.</p>'
                        . '<table style="font-family:sans-serif;font-size:14px;border-collapse:collapse">'
                        . '<tr><td style="padding:6px 20px 6px 0;color:#64748b;font-weight:600">Reference</td><td>' . e($ref) . '</td></tr>'
                        . '<tr><td style="padding:6px 20px 6px 0;color:#64748b;font-weight:600">WhatsApp</td><td>' . e($phone) . '</td></tr>'
                        . ($d['email'] !== '' ? '<tr><td style="padding:6px 20px 6px 0;color:#64748b;font-weight:600">Email</td><td>' . e($d['email']) . '</td></tr>' : '')
                        . '<tr><td style="padding:6px 20px 6px 0;color:#64748b;font-weight:600">Asked for</td><td>' . e(DEL_SCOPES[$d['scope']]) . '</td></tr>'
                        . ($d['message'] !== '' ? '<tr><td style="padding:6px 20px 6px 0;color:#64748b;font-weight:600;vertical-align:top">They added</td><td>' . nl2br(e($d['message'])) . '</td></tr>' : '')
                        . '</table>'
                        . '<p style="color:#b45309"><strong>This has a deadline.</strong> Confirm receipt to them '
                        . 'and complete it within 30 days.</p>'
                    );
                }
            } catch (\Throwable $e) { error_log('data-deletion mail: ' . $e->getMessage()); }
        } catch (\Throwable $e) {
            error_log('data-deletion save: ' . $e->getMessage());
        }

        if ($saved) {
            $success = true;
        } else {
            // Never claim we have the request when we do not. Give them the
            // channel that does not depend on this page working.
            $errors[] = 'Sorry — we could not record your request just now. Please WhatsApp or '
                      . 'email us instead and we will deal with it straight away. Nothing about '
                      . 'your rights depends on this form.';
        }
    }
}

$pageTitle = 'Delete My Data';
$metaDesc  = 'How to ask ' . $__companyName . ' to delete the personal information we hold about '
           . 'you, including your WhatsApp conversation with us.';
include __DIR__ . '/header.php';
?>

<!-- ══════════════════════════════════════════════════════
     PAGE HERO
══════════════════════════════════════════════════════════ -->
<section style="background:linear-gradient(135deg,#0f172a 0%,#1e293b 60%,#334155 100%);padding:64px 0 52px;position:relative;overflow:hidden">
    <div style="position:absolute;inset:0;background-image:linear-gradient(rgba(255,255,255,.022) 1px,transparent 1px),linear-gradient(90deg,rgba(255,255,255,.022) 1px,transparent 1px);background-size:50px 50px;pointer-events:none"></div>
    <div style="position:absolute;top:-80px;right:-60px;width:320px;height:320px;border-radius:50%;background:radial-gradient(rgba(37,99,235,.16),transparent 70%);pointer-events:none"></div>

    <div class="container-xl" style="position:relative">
        <nav style="font-size:13px;color:rgba(255,255,255,.38);margin-bottom:18px">
            <a href="<?= BASE_URL ?>/showroom/" style="color:rgba(255,255,255,.38);text-decoration:none">Home</a>
            <span style="margin:0 8px">›</span>
            Delete My Data
        </nav>

        <div class="row g-4 align-items-center">
            <div class="col-lg-7">
                <h1 style="font-size:clamp(28px,4.6vw,46px);font-weight:900;color:#fff;letter-spacing:-1.5px;line-height:1.1;margin:0 0 16px">
                    Delete My Data
                </h1>
                <p style="font-size:16px;color:rgba(255,255,255,.58);line-height:1.75;margin:0;max-width:620px">
                    You can ask us to delete the personal information we hold about you —
                    including your WhatsApp conversation with <?= e($__companyName) ?> —
                    at any time, for any reason, and without explaining yourself.
                    This page tells you exactly how, and what happens next.
                </p>
            </div>
            <div class="col-lg-5">
                <div style="background:rgba(255,255,255,.05);border:1px solid rgba(255,255,255,.1);border-radius:16px;padding:22px">
                    <div style="font-size:10.5px;font-weight:700;letter-spacing:.18em;text-transform:uppercase;color:rgba(255,255,255,.35);margin-bottom:14px">
                        In short
                    </div>
                    <?php foreach ([
                        ['fa-pen-to-square', 'Ask using the form below, on WhatsApp, or by email'],
                        ['fa-reply',         'We confirm we have your request within 2 working days'],
                        ['fa-trash-can',     'Everything we can delete is gone within 30 days'],
                        ['fa-circle-info',   'We tell you if anything had to be kept, and why'],
                    ] as $i => [$ico, $line]): ?>
                    <div style="display:flex;gap:12px;align-items:flex-start;<?= $i ? 'margin-top:13px' : '' ?>">
                        <i class="fa <?= $ico ?>" style="color:#60a5fa;font-size:13px;margin-top:4px;flex-shrink:0;width:14px"></i>
                        <span style="font-size:13.5px;color:rgba(255,255,255,.72);line-height:1.6"><?= $line ?></span>
                    </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- ══════════════════════════════════════════════════════
     WHAT WE HOLD · HOW TO ASK
══════════════════════════════════════════════════════════ -->
<section style="padding:56px 0 8px;background:#fff">
    <div class="container-xl">
        <div class="row g-5">

            <div class="col-lg-6">
                <h2 class="dd-h2">What we hold about you</h2>
                <p class="dd-p">
                    So that you can decide what to ask for, here is everything
                    <?= e($__companyName) ?> may be keeping:
                </p>
                <?php foreach ([
                    ['fa-brands fa-whatsapp', '#25d366', 'Your WhatsApp conversation',
                     'The messages you and our team exchanged, your WhatsApp display name and
                      number, and any photographs or documents sent either way. These are stored
                      on our own server, not only on a phone.'],
                    ['fa fa-comment-dots', '#2563eb', 'Enquiries you sent us',
                     'Vehicle enquiries, contact messages, service bookings and viewing requests
                      made through this website, with the name, number and email you gave.'],
                    ['fa fa-file-contract', '#d97706', 'Records of business we did together',
                     'If you bought, sold or serviced a vehicle with us: the quotation, invoice,
                      payment and job-card records that belong to that transaction.'],
                ] as [$ico, $color, $title, $text]): ?>
                <div class="dd-item">
                    <div class="dd-ico" style="background:<?= $color ?>18">
                        <i class="<?= $ico ?>" style="color:<?= $color ?>"></i>
                    </div>
                    <div>
                        <div class="dd-item-h"><?= $title ?></div>
                        <p class="dd-item-p"><?= $text ?></p>
                    </div>
                </div>
                <?php endforeach; ?>

                <?php
                /* Counted, not asserted. Three of these four depend on a
                   contact detail being filled in under Settings, so a heading
                   with a number typed into it is wrong the moment the yard
                   takes its landline off the website -- and a page that
                   miscounts its own list is the last page to be trusted about
                   anything else on it. */
                $ways = ['<strong>Use the form on this page.</strong> It is the quickest, and it
                          gives you a reference number you can quote if you need to chase it.'];
                if ($__waClean) {
                    $ways[] = '<strong>Send us <code>DELETE</code> on WhatsApp.</strong> Message '
                            . '<a href="https://wa.me/' . e($__waClean) . '" target="_blank" rel="noopener">'
                            . e($__whatsapp) . '</a> from the number you want removed — writing from '
                            . 'that number is itself how we know the request is yours.';
                }
                if ($__publicEmail) {
                    $ways[] = '<strong>Email us.</strong> Write to '
                            . '<a href="mailto:' . e($__publicEmail) . '?subject=Data%20deletion%20request">'
                            . e($__publicEmail) . '</a> with the subject <em>Data deletion request</em>, '
                            . 'and tell us the phone number you used with us.';
                }
                if ($__companyPhone) {
                    $ways[] = '<strong>Or simply ring us</strong> on '
                            . '<a href="tel:' . e($__companyPhone) . '">' . e($__companyPhone) . '</a> '
                            . 'and ask. We will put it in writing for you.';
                }
                $__n     = count($ways);
                $__count = ['One', 'Two', 'Three', 'Four', 'Five'][$__n - 1] ?? (string)$__n;
                ?>
                <h2 class="dd-h2" style="margin-top:40px">
                    <?= $__count ?> way<?= $__n === 1 ? '' : 's' ?> to ask</h2>
                <ol class="dd-ol">
                    <?php foreach ($ways as $__way): ?>
                    <li><?= $__way ?></li>
                    <?php endforeach; ?>
                </ol>

                <h2 class="dd-h2" style="margin-top:40px">What happens next</h2>
                <p class="dd-p">
                    We confirm we have your request within <strong>two working days</strong>,
                    and complete it within <strong>30 days</strong>. We may ask you one question
                    to be sure the request really comes from you — we would rather ask than
                    delete the wrong person's history. When it is done we write to you and say
                    what was removed.
                </p>

                <div class="dd-note">
                    <i class="fa fa-scale-balanced" aria-hidden="true"></i>
                    <div>
                        <strong>The one thing we may not be able to delete.</strong>
                        If you bought, sold or paid for something, the records of that
                        transaction have to be kept for tax and vehicle-ownership purposes,
                        and we are not permitted to erase them on request. Where that applies
                        we will tell you precisely which records they are. They are kept for
                        that purpose alone — never for marketing, and never shared.
                    </div>
                </div>

                <p class="dd-p" style="font-size:13px;color:var(--ink-3, #64748b);margin-top:22px">
                    Deleting your data does not cost anything and we will not treat you
                    differently for asking. If you are unhappy with how we handle your request,
                    you may complain to the Office of the Data Protection Commissioner in Kenya.
                </p>
            </div>

            <!-- ── The form ───────────────────────────────────────────── -->
            <div class="col-lg-6">
                <div class="dd-card" id="request">

                    <?php if ($success): ?>
                    <div style="text-align:center;padding:14px 0">
                        <div style="width:62px;height:62px;border-radius:50%;background:#dcfce7;display:flex;align-items:center;justify-content:center;margin:0 auto 18px">
                            <i class="fa fa-check" style="font-size:26px;color:#16a34a"></i>
                        </div>
                        <h2 style="font-size:21px;font-weight:800;color:#0f172a;margin:0 0 10px">
                            We have your request
                        </h2>
                        <p style="font-size:14.5px;color:#475569;line-height:1.7;margin:0 0 20px">
                            Keep this reference in case you need to chase it:
                        </p>
                        <div style="display:inline-block;background:#0f172a;color:#fff;border-radius:10px;
                                    padding:12px 24px;font-size:19px;font-weight:800;letter-spacing:.08em;margin-bottom:22px">
                            <?= e($ref) ?>
                        </div>
                        <p style="font-size:14px;color:#475569;line-height:1.75;margin:0">
                            Somebody will confirm it within two working days, and the deletion
                            will be complete within 30 days. If you hear nothing, write to
                            <?php if ($__publicEmail): ?>
                            <a href="mailto:<?= e($__publicEmail) ?>?subject=<?= e($ref) ?>"><?= e($__publicEmail) ?></a>
                            <?php else: ?>us<?php endif; ?>
                            quoting <?= e($ref) ?>.
                        </p>
                        <a href="<?= BASE_URL ?>/showroom/" class="dd-btn" style="margin-top:26px;text-decoration:none;display:inline-block">
                            Back to the showroom
                        </a>
                    </div>

                    <?php else: ?>
                    <h2 style="font-size:20px;font-weight:800;color:#0f172a;margin:0 0 6px">
                        Ask us to delete your data
                    </h2>
                    <p style="font-size:13.5px;color:#64748b;line-height:1.65;margin:0 0 22px">
                        Nothing here is shared with anyone. We use it only to find your records
                        and to write back to you.
                    </p>

                    <?php if ($errors): ?>
                    <div style="background:#fef2f2;border:1px solid #fecaca;border-radius:10px;padding:13px 16px;margin-bottom:20px">
                        <?php foreach ($errors as $err): ?>
                        <div style="font-size:13.5px;color:#991b1b;line-height:1.6;display:flex;gap:9px">
                            <i class="fa fa-circle-exclamation" style="margin-top:4px;flex-shrink:0"></i>
                            <span><?= $err ?></span>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>

                    <form method="post" action="#request" novalidate>
                        <div class="dd-field">
                            <label for="ddName">Your name <span style="color:#dc2626">*</span></label>
                            <input type="text" id="ddName" name="name" value="<?= e($d['name']) ?>"
                                   maxlength="150" autocomplete="name" required>
                        </div>

                        <div class="dd-field">
                            <label for="ddPhone">
                                Your WhatsApp number <span style="color:#dc2626">*</span>
                            </label>
                            <input type="tel" id="ddPhone" name="phone" value="<?= e($d['phone']) ?>"
                                   maxlength="30" autocomplete="tel" placeholder="07xx xxx xxx" required>
                            <div class="dd-hint">
                                The number you used to message us. It is how we find what to delete.
                            </div>
                        </div>

                        <div class="dd-field">
                            <label for="ddEmail">Your email <span class="dd-opt">optional</span></label>
                            <input type="email" id="ddEmail" name="email" value="<?= e($d['email']) ?>"
                                   maxlength="150" autocomplete="email">
                            <div class="dd-hint">
                                Give it if you would rather we wrote to you by email than on WhatsApp.
                            </div>
                        </div>

                        <div class="dd-field">
                            <label>What would you like deleted?</label>
                            <?php foreach (DEL_SCOPES as $key => $label): ?>
                            <label class="dd-radio<?= $d['scope'] === $key ? ' on' : '' ?>">
                                <input type="radio" name="scope" value="<?= $key ?>"
                                       <?= $d['scope'] === $key ? 'checked' : '' ?>>
                                <span><?= $label ?></span>
                            </label>
                            <?php endforeach; ?>
                        </div>

                        <div class="dd-field">
                            <label for="ddMsg">Anything you want to add <span class="dd-opt">optional</span></label>
                            <textarea id="ddMsg" name="message" rows="3" maxlength="2000"><?= e($d['message']) ?></textarea>
                        </div>

                        <button type="submit" class="dd-btn">
                            <i class="fa fa-trash-can me-2"></i>Send my deletion request
                        </button>
                        <p style="font-size:12px;color:#94a3b8;line-height:1.6;margin:14px 0 0">
                            You do not have to give a reason, and you can change your mind by
                            replying to our confirmation before the 30 days are up.
                        </p>
                    </form>
                    <?php endif; ?>
                </div>
            </div>

        </div>
    </div>
</section>

<style>
.dd-h2 { font-size: 20px; font-weight: 800; color: #0f172a; letter-spacing: -.3px; margin: 0 0 12px; }
.dd-p  { font-size: 14.5px; color: #475569; line-height: 1.8; margin: 0 0 18px; }
.dd-p strong { color: #0f172a; }

.dd-item { display: flex; gap: 14px; padding: 14px 0; border-bottom: 1px solid #f1f5f9; }
.dd-item:last-of-type { border-bottom: 0; }
.dd-ico {
    width: 38px; height: 38px; border-radius: 10px; flex-shrink: 0;
    display: flex; align-items: center; justify-content: center; font-size: 15px;
}
.dd-item-h { font-size: 14.5px; font-weight: 700; color: #0f172a; margin-bottom: 4px; }
.dd-item-p { font-size: 13.5px; color: #64748b; line-height: 1.7; margin: 0; }

.dd-ol { margin: 0; padding-left: 20px; }
.dd-ol li { font-size: 14.5px; color: #475569; line-height: 1.8; margin-bottom: 12px; }
.dd-ol li strong { color: #0f172a; }
.dd-ol a { color: #2563eb; font-weight: 600; }
.dd-ol code {
    background: #f1f5f9; color: #0f172a; border-radius: 4px;
    padding: 1px 6px; font-size: 13px; font-weight: 700;
}

.dd-note {
    display: flex; gap: 13px; background: #fffbeb; border: 1px solid #fde68a;
    border-radius: 12px; padding: 16px 18px; font-size: 13.5px; color: #78350f; line-height: 1.75;
}
.dd-note i { color: #d97706; font-size: 15px; margin-top: 4px; flex-shrink: 0; }
.dd-note strong { display: block; color: #78350f; margin-bottom: 4px; }

.dd-card {
    background: #fff; border: 1px solid #e2e8f0; border-radius: 18px;
    padding: 28px; box-shadow: 0 10px 40px rgba(15,23,42,.06); position: sticky; top: 92px;
}
@media (max-width: 991px) { .dd-card { position: static; } }

.dd-field { margin-bottom: 18px; }
.dd-field > label {
    display: block; font-size: 12.5px; font-weight: 700; color: #334155;
    margin-bottom: 7px; letter-spacing: .01em;
}
.dd-opt { font-weight: 500; color: #94a3b8; text-transform: lowercase; letter-spacing: 0; }
.dd-field input[type="text"], .dd-field input[type="tel"],
.dd-field input[type="email"], .dd-field textarea {
    width: 100%; border: 1px solid #cbd5e1; border-radius: 10px; padding: 11px 14px;
    font-size: 14.5px; color: #0f172a; font-family: inherit; background: #fff;
    transition: border-color .15s, box-shadow .15s;
}
.dd-field input:focus, .dd-field textarea:focus {
    outline: none; border-color: #2563eb; box-shadow: 0 0 0 3px rgba(37,99,235,.12);
}
.dd-field textarea { resize: vertical; }
.dd-hint { font-size: 12px; color: #94a3b8; line-height: 1.6; margin-top: 6px; }

.dd-radio {
    display: flex; align-items: flex-start; gap: 10px; cursor: pointer;
    border: 1px solid #cbd5e1; border-radius: 10px; padding: 12px 14px; margin-bottom: 9px;
    font-size: 14px; color: #334155; line-height: 1.5; transition: border-color .15s, background .15s;
}
.dd-radio:last-child { margin-bottom: 0; }
.dd-radio.on, .dd-radio:hover { border-color: #2563eb; background: #f8fafc; }
.dd-radio input { margin-top: 3px; accent-color: #2563eb; flex-shrink: 0; }

.dd-btn {
    width: 100%; background: #0f172a; color: #fff; border: 0; border-radius: 10px;
    padding: 14px 20px; font-size: 14px; font-weight: 700; font-family: inherit;
    cursor: pointer; transition: background .15s;
}
.dd-btn:hover { background: #1e293b; color: #fff; }
</style>

<script>
/* The chosen option is outlined, so the choice is visible without reading the
   radio itself. Delegated, because the panel is re-rendered on a failed post. */
document.addEventListener('change', function (ev) {
    if (!ev.target.matches('.dd-radio input[name="scope"]')) return;
    document.querySelectorAll('.dd-radio').forEach(function (l) { l.classList.remove('on'); });
    var lab = ev.target.closest('.dd-radio');
    if (lab) lab.classList.add('on');
});
</script>

<?php
/* None of the four phone tabs is this page, and the footer guesses "home" when
   a page does not say. An empty value says there is no tab to light. */
$showroomTab = '';
include __DIR__ . '/footer.php';
?>
